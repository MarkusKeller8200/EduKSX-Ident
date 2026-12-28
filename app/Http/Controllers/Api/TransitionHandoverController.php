<?php

namespace App\Http\Controllers\Api;

use App\Access\TransitionClaims;
use App\Access\TransitionTransfers;
use App\Models\ModuleInstance;
use App\Models\RoleAssignment;
use App\Models\Transition;
use App\Portal\PortalDates;
use App\Portal\PortalMail;
use App\Portal\PortalRoles;
use App\Portal\PortalUrl;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Bestätigte Zuweisungen im Übertritt (#37; Architektur KONZEPT-IDENT §3d UT14, UT16, IA13), Scope `ident:transitions.assign`:
 *
 * - `POST`, `GET` `/api/v1/transitions/{transition}/claims` und `DELETE …/claims/{claim}`: Einlösecodes als Hashwert
 * - `POST` `…/assignments`: Übergabe der Auswahl; wirksam erst mit der Bestätigung im Portal
 * - `GET` `…/assignments` und `DELETE …/assignments/{assignment}`: gültige Zuweisungen, Ende einer einzelnen
 *
 * Unbekannte, fremde und abgeschlossene Übertritte erhalten dieselbe Antwort 404. Fehler nennen nie gesendete Werte. Im
 * Protokoll stehen je Anfrage Instanz, Organisation, Übertritt, Anzahl und Ergebnis, nie Codes, Hashwerte, Subjekte oder
 * Kennungen einzelner Kinder.
 */
final class TransitionHandoverController
{
    use AnswersRegistry;

    public const MAX_BYTES = 131072;

    private const MAX_ENTRIES = 200;

    private const SCOPES = ['transition_class', 'transition_case', 'sending_organization'];

    public function __construct(private readonly TransitionClaims $claims, private readonly TransitionTransfers $transfers) {}

    public function deposit(Request $request, string $transition): JsonResponse
    {
        $instance = $this->instance($request, 'claims_deposit');
        $body = self::json($request, self::MAX_BYTES, 5);
        $claims = $body === null || ! self::keys($body, ['organization_id', 'claims']) ? null : $this->readClaims($body['claims']);
        if ($body === null || $claims === null || ! self::uuid($body['organization_id'])) {
            throw $this->invalid($instance, 'claims_deposit', 'transition-claims-request');
        }
        $url = $this->url('portal.transition.redeem');
        $found = $this->open($instance, $transition, $body['organization_id'], 'claims_deposit');
        $outcome = $this->claims->deposit($found->id, $found->organization_id, $claims);
        $this->log($instance, 'claims_deposit', $outcome === 'ok' ? 'accepted' : $outcome, $found, ['count' => count($claims)]);
        match ($outcome) {
            'ok' => null,
            'not_found' => throw $this->notFound(),
            'too_many' => throw new ProblemException(422, 'too_many_claims', 'Zu viele hinterlegte Einlösecodes in diesem Übertritt.'),
            'conflict' => throw new ProblemException(409, 'claim_conflict', 'Mindestens eine Kennung ist schon mit anderem Inhalt hinterlegt oder verbraucht.'),
        };

        return $this->claimStates($found, $url);
    }

    public function claims(Request $request, string $transition): JsonResponse
    {
        $instance = $this->instance($request, 'claims_read');
        $found = $this->open($instance, $transition, null, 'claims_read');
        $response = $this->claimStates($found, $this->url('portal.transition.redeem'));
        $this->log($instance, 'claims_read', 'accepted', $found, ['count' => count($response->getData(true)['claims'])]);

        return $response;
    }

    public function deleteClaim(Request $request, string $transition, string $claim): Response
    {
        $instance = $this->instance($request, 'claim_delete');
        $found = $this->open($instance, $transition, null, 'claim_delete');
        $deleted = self::uuid($claim) && $this->claims->delete($found->id, $found->organization_id, $claim);
        $this->log($instance, 'claim_delete', $deleted ? 'accepted' : 'not_found', $found, ['count' => $deleted ? 1 : 0]);

        return $deleted ? new Response('', 204, ['Cache-Control' => 'no-store']) : throw $this->notFound();
    }

    public function transfer(Request $request, string $transition): JsonResponse
    {
        $instance = $this->instance($request, 'transfer');
        $body = self::json($request, self::MAX_BYTES, 6);
        $entries = $body === null || ! self::keys($body, ['organization_id', 'nonce', 'assignments']) ? null : $this->readEntries($body['assignments']);
        if ($body === null || $entries === null || ! self::uuid($body['organization_id']) || ! is_string($body['nonce']) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $body['nonce']) !== 1) {
            throw $this->invalid($instance, 'transfer', 'transition-assignments-request');
        }
        $url = $this->url('portal.transition.confirm');
        $found = $this->open($instance, $transition, $body['organization_id'], 'transfer');
        if ($instance->return_url === null || $found->organization?->portal_enabled_at === null) {
            $this->log($instance, 'transfer', 'not_configured', $found, ['count' => count($entries)]);

            throw ProblemException::common(503, 'service_unavailable', 'Die Bestätigung im Portal ist für diese Schule oder Instanz nicht eingerichtet.');
        }
        $this->limit("ident-transition-entries:{$instance->id}", (int) config('ident.transitions.entries_per_day', 1000), 86400, count($entries),
            fn () => $this->log($instance, 'transfer', 'too_many', $found, ['count' => count($entries)]));
        $result = $this->transfers->receive($found->id, $found->organization_id, $instance->id, $body['nonce'], $entries);
        $this->log($instance, 'transfer', $result['outcome'], $found, ['count' => count($entries)]);
        $transfer = $result['transfer'] ?? throw ($result['outcome'] === 'conflict'
            ? new ProblemException(409, 'nonce_conflict', 'Dieser Einmalwert gehört schon zu einer Übergabe mit anderem Inhalt.') : $this->notFound());

        return $this->answer(['transfer_id' => $transfer->id, 'transition_id' => $found->id, 'organization_id' => $found->organization_id, 'nonce' => $transfer->nonce,
            'state' => 'awaiting_confirmation', 'received' => count($entries), 'expires_at' => self::time($transfer->expires_at), 'confirmation_url' => "{$url}?transfer={$transfer->id}"], 202);
    }

    public function assignments(Request $request, string $transition): JsonResponse
    {
        $instance = $this->instance($request, 'assignments_read');
        $found = $this->open($instance, $transition, null, 'assignments_read');
        $list = array_map(fn (RoleAssignment $a): array => ['assignment_id' => strtolower($a->id),
            ...($a->transition_claim_id === null ? ['sub' => (string) $a->account->subject] : ['claim_id' => $a->transition_claim_id]),
            'function_role' => $a->function_role, 'scope' => array_diff_key($a->scopes, ['transition' => true]), 'valid_until' => (string) PortalDates::lastDay($a->valid_until)],
            $this->transfers->valid($found));
        $this->log($instance, 'assignments_read', 'accepted', $found, ['count' => count($list)]);

        return $this->answer(['transition_id' => $found->id, 'organization_id' => $found->organization_id, 'generated_at' => self::time(now()), 'assignments' => $list]);
    }

    public function endAssignment(Request $request, string $transition, string $assignment, PortalRoles $roles): Response
    {
        $instance = $this->instance($request, 'assignment_end');
        $found = $this->open($instance, $transition, null, 'assignment_end');
        $this->limit("ident-transition-ends:{$instance->id}", (int) config('ident.transitions.ends_per_day', 300), 86400, 1,
            fn () => $this->log($instance, 'assignment_end', 'too_many', $found));
        $ended = self::uuid($assignment) ? $this->transfers->end($found, $assignment, 'registry/'.$instance->id) : null;
        $this->log($instance, 'assignment_end', $ended === null ? 'not_found' : 'accepted', $found, $ended === null ? [] : ['assignment_id' => $ended->id]);
        if ($ended === null) {
            throw $this->notFound();
        }
        PortalMail::transitionEnded($ended->organization, $ended->account, $roles->label($ended->function_role, $ended->organization_id));

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    private function instance(Request $request, string $step): ModuleInstance
    {
        return $this->registry($request, 'ident-transition-handover', fn (ModuleInstance $instance, string $outcome) => $this->log($instance, $step, $outcome));
    }

    /** Offener Übertritt einer Schule dieser Instanz; unbekannt, fremd und abgeschlossen sehen gleich aus (IA13). */
    private function open(ModuleInstance $instance, string $id, ?string $organizationId, string $step): Transition
    {
        $organizations = $this->organizations($instance);
        $found = ! self::uuid($id) || ($organizationId !== null && ! in_array($organizationId, $organizations, true)) ? null
            : Transition::query()->whereKey($id)->whereIn('organization_id', $organizationId === null ? $organizations : [$organizationId])->where('state', Transition::OPEN)->with('organization')->first();
        if ($found === null) {
            $this->log($instance, $step, 'not_found');

            throw $this->notFound();
        }

        return $found;
    }

    private function url(string $route): string
    {
        return PortalUrl::to($route) ?? throw ProblemException::common(503, 'service_unavailable', 'Das Portal von Ident ist nicht eingeschaltet.');
    }

    /** @return list<array{claim_id: string, claim_hash: string, expires_at: Carbon}>|null */
    private function readClaims(mixed $claims): ?array
    {
        if (! is_array($claims) || ! array_is_list($claims) || $claims === [] || count($claims) > self::MAX_ENTRIES) {
            return null;
        }
        $out = [];
        foreach ($claims as $claim) {
            if (! is_array($claim) || ! self::keys($claim, ['claim_id', 'claim_hash', 'expires_at']) || ! self::uuid($claim['claim_id'])
                || ! is_string($claim['claim_hash']) || preg_match('/^[0-9a-f]{64}$/D', $claim['claim_hash']) !== 1) {
                return null;
            }
            $end = self::readTime($claim['expires_at']);
            // eine Minute Spielraum für ungleiche Uhren
            if ($end === null || $end <= now() || $end > now()->addDays(TransitionClaims::DAYS)->addMinute()) {
                return null;
            }
            $out[] = ['claim_id' => $claim['claim_id'], 'claim_hash' => $claim['claim_hash'], 'expires_at' => $end];
        }

        return count(array_unique(array_column($out, 'claim_id'))) === count($out) && count(array_unique(array_column($out, 'claim_hash'))) === count($out) ? $out : null;
    }

    /** @return list<array{function_role: string, scope: array<string, string>, sending_organization: string, valid_until: string, sub?: string, claim_id?: string, anchor_organization_id?: string}>|null */
    private function readEntries(mixed $entries): ?array
    {
        if (! is_array($entries) || ! array_is_list($entries) || $entries === [] || count($entries) > self::MAX_ENTRIES) {
            return null;
        }
        $out = [];
        foreach ($entries as $entry) {
            $who = is_array($entry) && isset($entry['claim_id']) ? 'claim_id' : 'sub';
            $keys = ['function_role', 'scope', 'sending_organization', 'valid_until', $who];
            if (! is_array($entry) || ! self::keys($entry, isset($entry['anchor_organization_id']) ? [...$keys, 'anchor_organization_id'] : $keys)
                || ($who === 'claim_id' && (count($entries) !== 1 || ! self::uuid($entry['claim_id'])))
                || ($who === 'sub' && (! is_string($entry['sub']) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $entry['sub']) !== 1))
                || ! is_string($entry['function_role']) || strlen($entry['function_role']) > 120 || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,2}$/D', $entry['function_role']) !== 1
                || ! is_array($entry['scope']) || count($entry['scope']) !== 1 || ! in_array(array_key_first($entry['scope']), self::SCOPES, true) || ! self::uuid(array_values($entry['scope'])[0])
                || ($who === 'sub' && isset($entry['scope']['sending_organization']))
                || ! self::uuid($entry['sending_organization']) || (isset($entry['anchor_organization_id']) && ! self::uuid($entry['anchor_organization_id']))
                || ! self::day($entry['valid_until'])) {
                return null;
            }
            ksort($entry);
            $out[] = $entry;
        }

        /** @var list<array{function_role: string, scope: array<string, string>, sending_organization: string, valid_until: string, sub?: string, claim_id?: string, anchor_organization_id?: string}> $out */
        return $out;
    }

    /**
     * Genau diese Felder, keines mehr.
     *
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $keys
     */
    private static function keys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && array_diff($keys, array_keys($value)) === [];
    }

    private static function day(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) !== 1) {
            return false;
        }

        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $day !== false && $day->format('Y-m-d') === $value;
    }

    private static function readTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(\.[0-9]{1,9})?Z$/D', $value, $match) !== 1) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $match[1], new \DateTimeZone('UTC'));

        return $time !== false && $time->format('Y-m-d\TH:i:s') === $match[1] ? Carbon::instance($time) : null;
    }

    private static function time(\DateTimeInterface $at): string
    {
        return Carbon::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function claimStates(Transition $transition, string $url): JsonResponse
    {
        return $this->answer(['transition_id' => $transition->id, 'organization_id' => $transition->organization_id, 'generated_at' => self::time(now()),
            'claims' => $this->claims->states($transition->id), 'redeem_url' => $url]);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    private function invalid(ModuleInstance $instance, string $step, string $schema): ProblemException
    {
        $this->log($instance, $step, 'invalid');

        return new ProblemException(422, 'invalid_request', "Die Anfrage passt nicht zum Schema {$schema}.");
    }

    /** @param  array<string, mixed>  $details */
    private function log(ModuleInstance $instance, string $step, string $outcome, ?Transition $transition = null, array $details = []): void
    {
        SecurityLog::step("ident.transition.{$step}", $transition === null ? ['type' => 'module_instance', 'id' => (string) $instance->id] : ['type' => 'transition', 'id' => $transition->id],
            in_array($outcome, ['accepted', 'unchanged'], true) ? 'ok' : 'denied', $transition?->organization_id, ['outcome' => $outcome] + $details, null, new Actor('module', (string) $instance->id));
    }
}
