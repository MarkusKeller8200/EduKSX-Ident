<?php

namespace App\Http\Controllers\Api;

use App\Access\OrganizationAccess;
use App\Access\Staffing;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\ModuleInstance;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Besetzung als Stufe (#102, #95; Architektur KONZEPT-IDENT IA8, `spec/v2/access-staffing[-request]`, KONZEPT-ROLLEN
 * EA6–EA8, HI6): `POST /api/v1/access/staffing`. Abruf mit dem Dienst-Token einer Instanz (Scope
 * `ident:access.staffing`); das Modul kommt nur aus dem Token. Eine Organisation, der die Instanz nicht zugeordnet ist,
 * und eine unbekannte erhalten dieselbe Antwort 404.
 *
 * Die Antwort nennt nur die Stufe (none, one, many) und ob in den letzten 30 Tagen ein Entzug lag, nie Kennungen oder
 * eine Anzahl. Jede Abfrage, auch eine abgewiesene, steht im Sicherheitsprotokoll mit Instanz, Organisation und
 * Ergebnis, ohne Rollen und ohne Einmalwert (C4, 12 Monate, Zweck: Missbrauch durch Module erkennen).
 */
final class AccessStaffingController
{
    public const ACTION = 'ident.access_staffing';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __invoke(Request $request, OrganizationAccess $organizations, Staffing $staffing): JsonResponse
    {
        $instance = AuthenticateInstance::of($request);
        $this->limit("ident-access-staffing:{$instance->id}", (int) config('ident.access_staffing.per_minute', 30), 60, $instance, null);

        $body = $request->json()->all();
        $kind = $this->kind($body);
        if ($kind === null) {
            $this->log($instance, null, 'invalid');

            throw new ProblemException(422, 'invalid_request', 'Organisation (UUID), Einmalwert (16–64 Zeichen base64url) und genau eines von roles oder rights nötig.');
        }
        $organizationId = strtolower((string) $body['organization_id']);
        if (! in_array($organizationId, array_map('strtolower', $instance->organizationIds()), true)) {
            $this->log($instance, null, 'not_found');

            throw ProblemException::common(404, 'not_found', 'Nicht gefunden.');
        }
        $this->limit("ident-access-staffing-org:{$instance->id}:{$organizationId}", (int) config('ident.access_staffing.per_org_hour', 10), 3600, $instance, $organizationId);

        $module = $instance->module->module_key;
        if ($kind === 'roles') {
            /** @var list<string> $roles */
            $roles = array_values($body['roles']);
            $access = $organizations->for($instance->module, $organizationId) ?? [];
            if (array_diff($roles, Staffing::restrictingRoles($access)) !== []) {
                $this->log($instance, $organizationId, 'role_rejected');

                throw new ProblemException(422, 'invalid_request', 'Nur Modulrollen des eigenen Moduls mit dem Recht der eingeschränkten Bearbeitung laut freigegebenem Manifest.');
            }
            sort($roles);
            $result = $staffing->forRoles($organizationId, $module, $access, $roles);
        } else {
            $result = $staffing->forHold($organizationId);
        }
        $this->log($instance, $organizationId, 'ok', $kind);

        return new JsonResponse([
            'organization_id' => $organizationId,
            'module' => $module,
            'nonce' => $body['nonce'],
            'level' => $result['level'],
            'withdrawn_30d' => $result['withdrawn_30d'],
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ], 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Prüft die Anfrage nach `spec/v2/access-staffing-request` (C10) und gibt `roles` oder `rights` zurück.
     *
     * @param  array<mixed>  $body
     */
    private function kind(array $body): ?string
    {
        if (array_diff(array_keys($body), ['organization_id', 'nonce', 'roles', 'rights']) !== []
            || ! is_string($body['organization_id'] ?? null) || preg_match(self::UUID, $body['organization_id']) !== 1
            || ! is_string($body['nonce'] ?? null) || preg_match('/^[A-Za-z0-9_-]{16,64}$/', $body['nonce']) !== 1
            || array_key_exists('roles', $body) === array_key_exists('rights', $body)) {
            return null;
        }
        if (array_key_exists('rights', $body)) {
            return $body['rights'] === [Staffing::HOLD] ? 'rights' : null;
        }
        $roles = $body['roles'];
        if (! is_array($roles) || ! array_is_list($roles) || $roles === [] || count($roles) > 20) {
            return null;
        }
        foreach ($roles as $role) {
            if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,49}$/', $role) !== 1) {
                return null;
            }
        }

        return count(array_unique($roles)) === count($roles) ? 'roles' : null;
    }

    private function limit(string $key, int $max, int $decay, ModuleInstance $instance, ?string $organizationId): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $this->log($instance, $organizationId, 'too_many');

            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Abfragen; später erneut versuchen.',
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, $decay);
    }

    /** Protokoll ohne Rollen, Einmalwert und Ergebnisstufe (C4); `kind` nur roles oder rights. */
    private function log(ModuleInstance $instance, ?string $organizationId, string $result, ?string $kind = null): void
    {
        SecurityLog::step(self::ACTION, ['type' => 'module_instance', 'id' => (string) $instance->id],
            $result === 'ok' ? 'ok' : 'denied', $organizationId,
            array_filter(['module' => $instance->module->module_key, 'outcome' => $result, 'kind' => $kind]),
            null, new Actor('module', (string) $instance->id));
    }
}
