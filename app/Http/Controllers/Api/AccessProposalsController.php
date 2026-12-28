<?php

namespace App\Http\Controllers\Api;

use App\Access\AccessProposals;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\ModuleInstance;
use App\Models\Organization;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Lokal geführte Rollen übergeben (#159; Architektur KONZEPT-ROLLEN §8n UE3, UE4, KONZEPT-IDENT IA12):
 * `POST /api/v1/access/proposals`, Scope `ident:access.proposals`. Modul und Instanz kommen nur aus dem Token.
 *
 * Die Antwort bestätigt den Empfang und sagt nie, ob ein Konto bekannt ist oder was aus einem Eintrag wird. Fremde Schulen und
 * solche ohne Freigabe erhalten dieselbe Antwort 404. Im Protokoll stehen Instanz, Schule, Anzahl und Ergebnis, nie Subjekte.
 */
final class AccessProposalsController
{
    use AnswersRegistry;

    public const ACTION = 'ident.proposal.received';

    public const MAX_BYTES = 131072;

    private const MAX_ENTRIES = 200;

    private const SCOPES = ['organization', 'site', 'unit', 'level', 'class', 'group', 'subject', 'course', 'module'];

    public function __invoke(Request $request, AccessProposals $proposals): JsonResponse
    {
        $instance = AuthenticateInstance::of($request);
        if (! (bool) config('ident.access_proposals.enabled', false)) {
            throw ProblemException::common(503, 'service_unavailable', 'Vorschläge aus Modulen sind nicht eingeschaltet.');
        }
        $this->limit("ident-proposals:{$instance->id}", max(1, (int) config('ident.access_proposals.per_minute', 10)), 60, 1, fn () => $this->log($instance, 'too_many'));
        $body = self::json($request, self::MAX_BYTES, 6);
        $entries = $body === null || ! self::keys($body, ['organization_id', 'nonce', 'proposals']) ? null : self::entries($body['proposals']);
        if ($body === null || $entries === null || ! self::uuid($body['organization_id']) || ! is_string($body['nonce']) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $body['nonce']) !== 1) {
            $this->log($instance, 'invalid');

            throw new ProblemException(422, 'invalid_request', 'Die Anfrage entspricht nicht dem Schema access-proposals-request.');
        }
        $organization = in_array($body['organization_id'], $this->organizations($instance), true) ? Organization::query()->whereKey($body['organization_id'])->first() : null;
        if ($organization === null || ! AccessProposals::open($instance->module, $organization)) {
            $this->log($instance, 'not_found', $organization, count($entries));

            throw $this->notFound();
        }
        $this->limit("ident-proposal-entries:{$instance->id}", max(self::MAX_ENTRIES, (int) config('ident.access_proposals.entries_per_day', 1000)), 86400, count($entries),
            fn () => $this->log($instance, 'too_many', $organization, count($entries)));
        $result = $proposals->receive($instance, $organization, $body['nonce'], $entries);
        $this->log($instance, $result['outcome'], $organization, count($entries));
        $transfer = $result['transfer'] ?? throw new ProblemException(409, 'nonce_conflict', 'Dieser Einmalwert gehört schon zu einer Übergabe mit anderem Inhalt.');

        return new JsonResponse(['transfer_id' => $transfer->id, 'organization_id' => strtolower($transfer->organization_id), 'module' => $instance->module->module_key,
            'nonce' => $transfer->nonce, 'state' => 'awaiting_confirmation', 'received' => count($entries), 'expires_at' => $transfer->expires_at->copy()->utc()->format('Y-m-d\TH:i:s\Z')],
            202, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array{sub: string, role: string, scopes: array<string, string>, valid_until?: string}>|null */
    private static function entries(mixed $given): ?array
    {
        if (! is_array($given) || ! array_is_list($given) || $given === [] || count($given) > self::MAX_ENTRIES) {
            return null;
        }
        $out = [];
        $seen = [];
        foreach ($given as $entry) {
            if (! is_array($entry) || ! self::keys($entry, ['sub', 'role', 'scopes'], ['valid_until']) || ! self::key($entry['sub'])
                || ! is_string($entry['role']) || preg_match('/^[a-z][a-z0-9_]{0,49}$/D', $entry['role']) !== 1 || ! is_array($entry['scopes']) || $entry['scopes'] === []) {
                return null;
            }
            $scopes = [];
            foreach ($entry['scopes'] as $type => $id) {
                if (! in_array($type, self::SCOPES, true) || ! self::key($id)) {
                    return null;
                }
                $scopes[$type] = $id;
            }
            if (isset($seen["{$entry['sub']}|{$entry['role']}"])) {
                return null;   // je Konto und Rolle höchstens ein Eintrag (UE7)
            }
            $seen["{$entry['sub']}|{$entry['role']}"] = true;
            $item = ['sub' => $entry['sub'], 'role' => $entry['role'], 'scopes' => $scopes];
            if (array_key_exists('valid_until', $entry)) {
                $until = $entry['valid_until'];
                $day = is_string($until) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) === 1 ? Carbon::createFromFormat('!Y-m-d', $until) : null;
                if ($day === null || $day->toDateString() !== $until) {
                    return null;
                }
                $item['valid_until'] = $until;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $required
     * @param  list<string>  $optional
     */
    private static function keys(array $value, array $required, array $optional = []): bool
    {
        return array_diff($required, array_keys($value)) === [] && array_diff(array_keys($value), $required, $optional) === [];
    }

    /** @phpstan-assert-if-true string $value */
    private static function key(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $value) === 1;
    }

    private function log(ModuleInstance $instance, string $outcome, ?Organization $organization = null, ?int $count = null): void
    {
        SecurityLog::step(self::ACTION, ['type' => 'module_instance', 'id' => $instance->id], in_array($outcome, ['accepted', 'unchanged'], true) ? 'ok' : 'denied', $organization?->id,
            array_filter(['module' => $instance->module->module_key, 'outcome' => $outcome, 'count' => $count]), null, new Actor('module', $instance->id));
    }
}
