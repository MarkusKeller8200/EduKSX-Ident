<?php

namespace App\Console\Commands;

use App\Holds\OperatorHolds;
use App\Models\Organization;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Halt auf dem Sicherheitsprotokoll von Ident (#96, KONZEPT-ROLLEN §8a HI11): beantragen durch eine Betreiberperson,
 * bestätigen durch eine zweite.
 *
 *     php artisan ident:hold entries --organization="<Schule>" [--from=JJJJ-MM-TT --to=JJJJ-MM-TT]   (Einträge zum Auswählen)
 *     php artisan ident:hold place --organization="<Schule>" --case=ISV-2026-014 --kind=incident --review-on=2027-03-31 --event=<event_id> [--event=…] [--target=<art>:<id>] [--from=… --to=…] [--own-initiative]
 *     php artisan ident:hold extend <halt> --review-on=2027-06-30
 *     php artisan ident:hold release <halt>
 *     php artisan ident:hold confirm <antrag>      (andere Betreiberperson)
 *     php artisan ident:hold reject <antrag>       (ablehnen oder eigenen Antrag zurückziehen)
 *     php artisan ident:hold list --organization="<Schule>"
 *
 * Geschäftsnummer ohne Namen. Das Sicherheitsprotokoll nennt Schritt und Kürzel, nie Geschäftsnummer oder Auswahl.
 */
final class ManageHolds extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:hold {action : entries, place, extend, release, confirm, reject, list}
        {id? : Halt (extend, release) oder Antrag (confirm, reject)}
        {--organization= : Name oder UUID der Organisation (entries, place, extend, release, list)}
        {--case= : Geschäftsnummer, keine Namen (place)}
        {--kind= : incident, request oder proceeding (place)}
        {--review-on= : Datum der Überprüfung JJJJ-MM-TT, höchstens ein Jahr voraus (place, extend)}
        {--event=* : event_id eines Eintrags im Sicherheitsprotokoll (place)}
        {--target= : Ziel der Einträge als <art>:<id> (place)}
        {--from= : Zeitraum ab JJJJ-MM-TT (entries, place)}
        {--to= : Zeitraum bis JJJJ-MM-TT (entries, place)}
        {--own-initiative : Eigener Anlass des Betriebs, nur bei Sicherheitsvorfall der Plattform oder behördlicher Anordnung (DZ6); Schule ohne Namen benachrichtigen (place)}
        {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Halt auf dem Sicherheitsprotokoll von Ident beantragen, bestätigen, ablehnen oder anzeigen (zweite Betreiberperson)';

    public function handle(OperatorHolds $holds): int
    {
        $operator = $this->operator();
        if ($operator === null) {
            return self::FAILURE;
        }
        $action = (string) $this->argument('action');
        try {
            return match ($action) {
                OperatorHolds::PLACE, OperatorHolds::EXTEND, OperatorHolds::RELEASE => $this->request($holds, $operator, $action),
                'confirm' => $this->confirmRequest($holds, $operator),
                'reject' => $this->rejectRequest($holds, $operator),
                'list' => $this->listHolds($holds),
                'entries' => $this->entries($operator),
                default => $this->reject('Unbekannte Aktion «'.$action.'».'),
            };
        } catch (InvalidArgumentException $e) {
            return $this->reject($e->getMessage());   // feste Texte aus OperatorHolds bzw. SecurityHolds
        }
    }

    private function request(OperatorHolds $holds, string $operator, string $step): int
    {
        $organization = $this->organization();
        if ($organization === null) {
            return $this->reject('Organisation unbekannt (--organization).');
        }
        $payload = ['review_on' => $this->option('review-on'), 'hold_id' => $this->argument('id')];
        if ($step === OperatorHolds::PLACE) {
            $target = $this->option('target');
            $payload = ['case_ref' => $this->option('case'), 'kind' => $this->option('kind'), 'review_on' => $this->option('review-on'),
                'event_ids' => (array) $this->option('event'), 'own_initiative' => (bool) $this->option('own-initiative'),
                'from' => $this->option('from'), 'to' => $this->option('to')];
            if (is_string($target) && $target !== '') {
                [$type, $id] = array_pad(explode(':', $target, 2), 2, '');
                $payload['target'] = ['type' => $type, 'id' => $id];
            }
            $payload = array_filter($payload, fn ($v) => $v !== null && $v !== []);
        }
        $id = $holds->request($operator, (string) $organization->id, $step, $payload);
        $this->info("Antrag {$id} gestellt. Eine zweite Betreiberperson bestätigt mit: php artisan ident:hold confirm {$id}");

        return self::SUCCESS;
    }

    private function confirmRequest(OperatorHolds $holds, string $operator): int
    {
        $result = $holds->confirm($operator, (string) $this->argument('id'));
        $this->info(match ($result['step']) {
            OperatorHolds::PLACE => "Halt {$result['hold_id']} gesetzt.",
            OperatorHolds::EXTEND => "Halt {$result['hold_id']} verschoben.",
            default => "Halt {$result['hold_id']} aufgehoben.",
        });
        if ($result['own_initiative']) {
            // HI11: Setzt der Betrieb den Halt aus eigenem Anlass, meldet er ihn der betroffenen Schule
            $this->warn('Aus eigenem Anlass gesetzt: die betroffene Schule benachrichtigen (BETRIEB.md §12).');
        }

        return self::SUCCESS;
    }

    private function rejectRequest(OperatorHolds $holds, string $operator): int
    {
        $holds->reject($operator, (string) $this->argument('id'));
        $this->info('Antrag abgelehnt.');

        return self::SUCCESS;
    }

    private function listHolds(OperatorHolds $holds): int
    {
        $organization = $this->organization();
        if ($organization === null) {
            return $this->reject('Organisation unbekannt (--organization).');
        }
        $this->table(['Halt', 'Art', 'Geschäftsnummer', 'Überprüfung', 'Einträge', 'Fällig'],
            array_map(fn (array $h) => [$h['id'], $h['kind'], $h['case_ref'], $h['review_on'], $h['entries'], $h['overdue'] ? 'ja' : 'nein'],
                SecurityHolds::open((string) $organization->id)));
        $this->table(['Antrag', 'Schritt', 'Halt', 'Geschäftsnummer', 'Überprüfung', 'Von', 'Seit'],
            array_map(fn (array $r) => [$r['id'], $r['step'], $r['hold_id'] ?? '–', $r['case_ref'] ?? '–', $r['review_on'] ?? '–',
                $r['requested_by'], $r['requested_at']], $holds->pending((string) $organization->id)));

        return self::SUCCESS;
    }

    /** Einträge der Organisation zum Auswählen (höchstens 200, neueste zuerst); die Einsicht steht im Protokoll. */
    private function entries(string $operator): int
    {
        $organization = $this->organization();
        if ($organization === null) {
            return $this->reject('Organisation unbekannt (--organization).');
        }
        $query = DB::table(SecurityLog::table())->where('organization_id', $organization->id)->whereNull('erased_at');
        foreach (['from' => '>=', 'to' => '<='] as $option => $operatorSign) {
            $value = $this->option($option);
            if (is_string($value) && $value !== '') {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                    return $this->reject('Zeitraum als JJJJ-MM-TT angeben.');
                }
                $query->where('occurred_at', $operatorSign, $value.($option === 'from' ? ' 00:00:00' : ' 23:59:59'));
            }
        }
        $rows = $query->orderByDesc('id')->limit(200)->get(['event_id', 'occurred_at', 'action', 'reason', 'target_type', 'target_id']);
        $this->table(['event_id', 'Zeitpunkt', 'Aktion', 'Grund', 'Ziel'], $rows->map(fn ($r) => [$r->event_id, $r->occurred_at,
            $r->action, $r->reason ?? '–', $r->target_type !== null ? $r->target_type.':'.$r->target_id : '–'])->all());
        SecurityLog::step('ident.hold_entries_viewed', null, 'ok', (string) $organization->id, ['entries' => $rows->count()],
            "Betreiber {$operator}", new Actor('operator'));

        return self::SUCCESS;
    }

    private function organization(): ?Organization
    {
        $ref = (string) $this->option('organization');
        if ($ref === '') {
            return null;
        }

        return Str::isUuid($ref) ? Organization::query()->find($ref) : Organization::query()->where('name', $ref)->first();
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
