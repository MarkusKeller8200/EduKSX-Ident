<?php

namespace App\Holds;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Halt auf dem Sicherheitsprotokoll von Ident durch den Plattformbetrieb (#96, KONZEPT-ROLLEN §8a HI11, Muster Core
 * E41): Setzen, Verschieben und Aufheben werden von einer Betreiberperson beantragt und wirken erst, wenn eine
 * **andere** Betreiberperson bestätigt. Wer von der Auswahl erfasst ist (eigene Betreibereinträge), beantragt und
 * bestätigt nicht.
 *
 * Anträge stehen in `security_hold_requests` aus eduksx/core (wie `Access\AuditHolds` im lokalen Betrieb), mit dem
 * Betreiberkürzel als `requested_by_id`/`decided_by_id`. Geschäftsnummer und Auswahl stehen nur, solange der Antrag
 * offen ist; Fristen und Bereinigung wie im Core (`AuditHolds::prune`, DB-Standard A7a Regel 8, DB-E25). Der Halt
 * selbst ist `Security\SecurityHolds` (höchstens 5 Jahre, Überprüfung höchstens ein Jahr voraus).
 *
 * Organisatorische Massnahme, bis es persönliche, angemeldete Betreiberkennungen mit zweitem Faktor gibt (#36): Das
 * Kürzel ist nicht technisch an eine Person gebunden (DSFA I8).
 */
final class OperatorHolds
{
    public const PLACE = 'place';

    public const EXTEND = 'extend';

    public const RELEASE = 'release';

    public const STEPS = [self::PLACE, self::EXTEND, self::RELEASE];

    private const TABLE = SecurityHolds::REQUESTS;

    /**
     * Schritt beantragen.
     *
     * @param  array<string, mixed>  $payload  `place`: `case_ref`, `kind`, `review_on` (JJJJ-MM-TT), Auswahl `event_ids` (Liste) oder `target` (`type`, `id`), wahlweise `from`/`to` (JJJJ-MM-TT), `own_initiative` (bool); `extend`: `hold_id`, `review_on`; `release`: `hold_id`
     * @return string ID des Antrags
     *
     * @throws InvalidArgumentException bei ungültigen Angaben oder wenn die Betreiberperson von der Auswahl erfasst ist
     */
    public function request(string $operator, string $organizationId, string $step, array $payload): string
    {
        $organizationId = strtolower($organizationId);
        $clean = $this->clean($organizationId, $step, $payload);
        $holdId = is_string($clean['hold_id'] ?? null) ? $clean['hold_id'] : null;
        if ($this->covers($organizationId, $clean, $operator)) {
            $this->log('ident.hold_requested', null, 'denied', $organizationId, ['step' => $step, 'covered' => true], $operator);
            throw new InvalidArgumentException('Die Auswahl erfasst eigene Einträge: Diesen Halt beantragt eine andere Betreiberperson.');
        }
        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'organization_id' => $organizationId, 'security_hold_id' => $holdId, 'step' => $step, 'state' => 'open',
                'payload' => json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'requested_by_id' => self::by($operator),
                'decided_by_id' => null, 'decided_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('Zu diesem Halt ist schon ein Antrag offen.');
        }
        $this->log('ident.hold_requested', $id, 'ok', $organizationId,
            ['step' => $step, 'own_initiative' => (bool) ($clean['own_initiative'] ?? false)], $operator);

        return $id;
    }

    /**
     * Antrag als zweite Betreiberperson bestätigen: Der Schritt wird ausgeführt.
     *
     * @return array{hold_id: string, step: string, organization_id: string, own_initiative: bool}
     *
     * @throws InvalidArgumentException beim eigenen Antrag, wenn die Person von der Auswahl erfasst ist oder der Schritt nicht mehr möglich ist
     */
    public function confirm(string $operator, string $requestId): array
    {
        $request = $this->open($requestId);
        $org = $request['organization_id'];
        if ($request['requested_by'] === self::by($operator)) {
            $this->log('ident.hold_confirmed', $request['id'], 'denied', $org, ['own' => true], $operator);
            throw new InvalidArgumentException('Den eigenen Antrag bestätigt eine zweite Betreiberperson.');
        }
        $payload = $request['payload'];
        if ($this->covers($org, $payload, $operator)) {
            $this->log('ident.hold_confirmed', $request['id'], 'denied', $org, ['covered' => true], $operator);
            throw new InvalidArgumentException('Die Auswahl erfasst eigene Einträge: Diesen Halt bestätigt eine andere Betreiberperson.');
        }
        $actor = new Actor('operator');
        $holdId = DB::transaction(function () use ($request, $payload, $org, $operator, $actor): string {
            $holdId = match ($request['step']) {
                self::PLACE => SecurityHolds::place($org, (string) $payload['case_ref'], (string) $payload['kind'], $this->select($payload),
                    new DateTimeImmutable((string) $payload['review_on'].'T00:00:00Z'), null, $actor),
                self::EXTEND => $this->extend($org, (string) $payload['hold_id'], (string) $payload['review_on'], $actor),
                default => $this->release($org, (string) $payload['hold_id'], $actor),
            };
            $this->decide($request['id'], 'confirmed', $operator, $holdId);
            if ($request['step'] === self::RELEASE) {
                SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => $request['id']]);
            }

            return $holdId;
        });
        $this->log('ident.hold_confirmed', $request['id'], 'ok', $org, ['step' => $request['step'], 'hold' => $holdId], $operator);

        return ['hold_id' => $holdId, 'step' => $request['step'], 'organization_id' => $org,
            'own_initiative' => (bool) ($payload['own_initiative'] ?? false)];
    }

    /** Antrag ablehnen oder, als antragstellende Betreiberperson, zurückziehen. */
    public function reject(string $operator, string $requestId): void
    {
        $request = $this->open($requestId);
        $withdrawn = $request['requested_by'] === self::by($operator);
        // wer von der Auswahl erfasst ist, verhindert den Halt auch nicht durch Ablehnen; den eigenen Antrag zurückziehen geht
        if (! $withdrawn && $this->covers($request['organization_id'], $request['payload'], $operator)) {
            $this->log('ident.hold_rejected', $request['id'], 'denied', $request['organization_id'], ['covered' => true], $operator);
            throw new InvalidArgumentException('Die Auswahl erfasst eigene Einträge: Diesen Antrag lehnt eine andere Betreiberperson ab.');
        }
        $this->decide($request['id'], 'rejected', $operator, $request['hold_id']);
        SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => $request['id']]);
        $this->log('ident.hold_rejected', $request['id'], 'ok', $request['organization_id'],
            ['step' => $request['step'], 'withdrawn' => $withdrawn], $operator);
    }

    /**
     * Offene Anträge einer Organisation (für die Übersicht der Betreiberpersonen).
     *
     * @return list<array{id: string, step: string, hold_id: ?string, case_ref: ?string, review_on: ?string, requested_by: string, requested_at: string}>
     */
    public function pending(string $organizationId): array
    {
        $list = [];
        foreach (DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', 'open')
            ->orderBy('created_at')->get() as $row) {
            $payload = self::decode($row->payload);
            $list[] = ['id' => (string) $row->id, 'step' => (string) $row->step,
                'hold_id' => is_string($row->security_hold_id) ? $row->security_hold_id : null,
                'case_ref' => is_string($payload['case_ref'] ?? null) ? $payload['case_ref'] : null,
                'review_on' => is_string($payload['review_on'] ?? null) ? $payload['review_on'] : null,
                'requested_by' => (string) $row->requested_by_id, 'requested_at' => (string) $row->created_at];
        }

        return $list;
    }

    /** Kennung der Betreiberperson in den Anträgen; Gross-/Kleinschreibung zählt nicht (sonst «AB» ≠ «ab»). */
    private static function by(string $operator): string
    {
        return 'operator:'.strtolower($operator);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function clean(string $organizationId, string $step, array $payload): array
    {
        if (! Str::isUuid($organizationId) || ! in_array($step, self::STEPS, true)) {
            throw new InvalidArgumentException('Organisation oder Schritt ungültig.');
        }
        $review = $payload['review_on'] ?? null;
        $validDate = fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1
            && DateTimeImmutable::createFromFormat('!Y-m-d', $d) !== false;
        // dieselbe Grenze wie SecurityHolds: in der Zukunft und höchstens ein Jahr voraus (sonst bleibt ein unbrauchbarer Antrag offen)
        $today = CarbonImmutable::now('UTC')->startOfDay();
        if (is_string($review) && $validDate($review) && ($review <= $today->toDateString() || $review > $today->addYear()->toDateString())) {
            throw new InvalidArgumentException('Das Datum der Überprüfung liegt in der Zukunft und höchstens ein Jahr voraus.');
        }
        if ($step !== self::PLACE) {
            $holdId = strtolower((string) ($payload['hold_id'] ?? ''));
            $open = array_column(SecurityHolds::open($organizationId), 'id');
            if (! in_array($holdId, $open, true)) {
                throw new InvalidArgumentException('Halt unbekannt oder bereits aufgehoben.');
            }
            if ($step === self::EXTEND && ! $validDate($review)) {
                throw new InvalidArgumentException('Datum der Überprüfung fehlt (JJJJ-MM-TT).');
            }

            return $step === self::EXTEND ? ['hold_id' => $holdId, 'review_on' => $review] : ['hold_id' => $holdId];
        }

        $case = trim((string) ($payload['case_ref'] ?? ''));
        $kind = (string) ($payload['kind'] ?? '');
        if (preg_match(SecurityHolds::CASE_PATTERN, $case) !== 1 || ! in_array($kind, SecurityHolds::KINDS, true) || ! $validDate($review)) {
            throw new InvalidArgumentException('Geschäftsnummer (ohne Namen), Art (incident, request, proceeding) und Datum der Überprüfung (JJJJ-MM-TT) sind Pflicht.');
        }
        $clean = ['case_ref' => $case, 'kind' => $kind, 'review_on' => $review, 'own_initiative' => (bool) ($payload['own_initiative'] ?? false)];
        $events = array_values(array_unique(array_map(fn ($e) => strtolower((string) $e), (array) ($payload['event_ids'] ?? []))));
        foreach ($events as $event) {
            if (! Str::isUuid($event)) {
                throw new InvalidArgumentException('Einträge als event_id (UUID) angeben.');
            }
        }
        $target = $payload['target'] ?? null;
        if ($events === [] && ! is_array($target)) {
            throw new InvalidArgumentException('Auswahl fehlt (Einträge oder Ziel). Einen Halt für die ganze Organisation gibt es nicht.');
        }
        if ($events !== []) {
            $clean['event_ids'] = $events;
        }
        if (is_array($target)) {
            if (! is_string($target['type'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $target['type']) !== 1
                || ! is_string($target['id'] ?? null) || $target['id'] === '' || strlen($target['id']) > 100) {
                throw new InvalidArgumentException('Ziel als <art>:<id> angeben.');
            }
            $clean['target'] = ['type' => $target['type'], 'id' => strtolower($target['id'])];
        }
        foreach (['from', 'to'] as $key) {
            if (isset($payload[$key])) {
                if (! $validDate($payload[$key])) {
                    throw new InvalidArgumentException('Zeitraum als JJJJ-MM-TT angeben.');
                }
                $clean[$key] = $payload[$key];
            }
        }
        if (! $this->selection($organizationId, $clean)->exists()) {
            throw new InvalidArgumentException('Die Auswahl trifft keinen Eintrag dieser Organisation.');
        }

        return $clean;
    }

    /**
     * Erfasst die Auswahl Einträge dieser Betreiberperson? (HI11: wer erfasst ist, beantragt und bestätigt nicht)
     *
     * @param  array<string, mixed>  $payload
     */
    private function covers(string $organizationId, array $payload, string $operator): bool
    {
        if (isset($payload['hold_id'])) {
            $ids = DB::table(SecurityHolds::ENTRIES)->where('security_hold_id', $payload['hold_id'])->pluck('security_event_id')->all();
            $query = DB::table(SecurityLog::table())->whereIn('id', $ids);
        } else {
            $query = $this->selection($organizationId, $payload);
        }

        return $query->whereRaw('lower("reason") = ?', ['betreiber '.strtolower($operator)])->exists();
    }

    /** @param  array<string, mixed>  $payload */
    private function selection(string $organizationId, array $payload): Builder
    {
        $query = DB::table(SecurityLog::table())->where('organization_id', $organizationId)->whereNull('erased_at');
        if (isset($payload['event_ids'])) {
            $query->whereIn('event_id', (array) $payload['event_ids']);
        }
        if (isset($payload['target']) && is_array($payload['target'])) {
            $query->where('target_type', (string) $payload['target']['type'])->where('target_id', (string) $payload['target']['id']);
        }
        if (isset($payload['from'])) {
            $query->where('occurred_at', '>=', (string) $payload['from'].' 00:00:00');
        }
        if (isset($payload['to'])) {
            $query->where('occurred_at', '<=', (string) $payload['to'].' 23:59:59');
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{event_ids?: list<string>, target?: array{type: string, id: string}, from?: DateTimeImmutable, to?: DateTimeImmutable}
     */
    private function select(array $payload): array
    {
        $select = [];
        if (isset($payload['event_ids'])) {
            $select['event_ids'] = array_values(array_map('strval', (array) $payload['event_ids']));
        }
        if (isset($payload['target']) && is_array($payload['target'])) {
            $select['target'] = ['type' => (string) $payload['target']['type'], 'id' => (string) $payload['target']['id']];
        }
        if (isset($payload['from'])) {
            $select['from'] = new DateTimeImmutable((string) $payload['from'].'T00:00:00Z');
        }
        if (isset($payload['to'])) {
            $select['to'] = new DateTimeImmutable((string) $payload['to'].'T23:59:59Z');
        }

        return $select;
    }

    private function extend(string $org, string $holdId, string $review, Actor $actor): string
    {
        SecurityHolds::extend($org, $holdId, new DateTimeImmutable($review.'T00:00:00Z'), $actor);

        return $holdId;
    }

    private function release(string $org, string $holdId, Actor $actor): string
    {
        SecurityHolds::release($org, $holdId, $actor);

        return $holdId;
    }

    /** @return array{id: string, organization_id: string, step: string, hold_id: ?string, requested_by: string, payload: array<string, mixed>} */
    private function open(string $requestId): array
    {
        $row = Str::isUuid($requestId) ? DB::table(self::TABLE)->where('id', strtolower($requestId))->where('state', 'open')->first() : null;
        if ($row === null) {
            throw new InvalidArgumentException('Antrag unbekannt oder schon entschieden.');
        }

        return ['id' => (string) $row->id, 'organization_id' => (string) $row->organization_id, 'step' => (string) $row->step,
            'hold_id' => is_string($row->security_hold_id) ? $row->security_hold_id : null,
            'requested_by' => (string) $row->requested_by_id, 'payload' => self::decode($row->payload)];
    }

    private function decide(string $requestId, string $state, string $operator, ?string $holdId): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $changed = DB::table(self::TABLE)->where('id', $requestId)->where('state', 'open')->update(['state' => $state,
            'payload' => null, 'decided_by_id' => self::by($operator), 'decided_at' => $now, 'security_hold_id' => $holdId,
            'updated_at' => $now]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Antrag unbekannt oder schon entschieden.');
        }
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $payload): array
    {
        $data = is_string($payload) ? json_decode($payload, true) : null;

        return is_array($data) ? $data : [];
    }

    /** @param  array<string, mixed>  $details  ohne Geschäftsnummer und ohne Auswahl */
    private function log(string $action, ?string $requestId, string $result, string $organizationId, array $details, string $operator): void
    {
        SecurityLog::step($action, $requestId === null ? null : ['type' => SecurityHolds::REQUEST_TARGET, 'id' => $requestId], $result,
            $organizationId, $details, "Betreiber {$operator}", new Actor('operator'));
    }
}
