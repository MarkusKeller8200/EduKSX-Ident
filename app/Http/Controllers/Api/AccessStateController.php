<?php

namespace App\Http\Controllers\Api;

use App\Access\AccessChanges;
use App\Access\AccessRegister;
use App\Access\PlatformManifest;
use App\Http\Middleware\AuthenticateInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sperr- und Sicherheitsversionsstand (#36, E52, R18; Architektur KONZEPT-IDENT IA1–IA6, `spec/v2/access-state`):
 * `GET /api/v1/access/state?organization_id=…&since=…`. Abruf mit dem Dienst-Token einer Instanz (Scope
 * `ident:access.state`). `context=platform` ohne Organisation liefert den Stand der Plattform des Moduls (E62), sofern
 * sein freigegebenes Manifest Plattformrollen kennt. Das Modul kommt nur aus dem Token (IA2); eine Organisation, der die Instanz nicht zugeordnet
 * ist, und eine unbekannte erhalten dieselbe Antwort 404 (A10). Ohne `since`, mit einem zu alten oder einem
 * unbekannten `since` liefert Ident den vollständigen Stand.
 *
 * `released=1` legt den freigegebenen Stand der Rechte bei (#166, IA10); ohne den Parameter bleibt die Antwort gleich.
 *
 * Protokoll je Abruf nur mit Instanz, Organisation, `since`, Anzahl, Ergebnis und ob der Stand der Rechte verlangt wurde, ohne Kennungen (IA3, A12).
 */
final class AccessStateController
{
    public function __invoke(Request $request, AccessChanges $changes, AccessRegister $register): JsonResponse
    {
        $instance = AuthenticateInstance::of($request);
        $key = "ident-access-state:{$instance->id}";
        if (RateLimiter::tooManyAttempts($key, (int) config('ident.access_state.per_minute', 600))) {
            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Abfragen; später erneut versuchen.',
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, 60);

        $context = $request->query('context', 'organization');
        $organizationId = $request->query('organization_id');
        $since = $request->query('since');
        $released = $request->query('released');
        $platform = $context === 'platform';
        if (($platform ? $organizationId !== null : $context !== 'organization' || ! is_string($organizationId)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $organizationId) !== 1)
            || ($since !== null && (! is_string($since) || preg_match('/^(0|[1-9][0-9]{0,17})$/', $since) !== 1))
            || ! in_array($released, [null, '0', '1'], true)) {
            Log::info('ident.access_state', ['instance' => $instance->id, 'result' => 'invalid']);

            throw new ProblemException(422, 'invalid_request', 'Organisation (UUID) nötig, im Kontext «platform» keine; since nur als ganze Zahl, released nur 0 oder 1.');
        }
        $organizationId = is_string($organizationId) ? strtolower($organizationId) : null;
        $known = $platform ? PlatformManifest::roles($register->current($instance->module)->access ?? []) !== []
            : in_array($organizationId, array_map('strtolower', $instance->organizationIds()), true);
        if (! $known) {
            Log::info('ident.access_state', ['instance' => $instance->id, 'result' => 'not_found']);

            throw ProblemException::common(404, 'not_found', 'Nicht gefunden.');
        }

        $state = $changes->state($organizationId, $instance->module->module_key, $since === null ? null : (int) $since, $released === '1');
        Log::info('ident.access_state', ['instance' => $instance->id, 'context' => $platform ? 'platform' : 'organization', 'organization_id' => $organizationId,
            'since' => $since === null ? null : (int) $since, 'entries' => count($state['entries']),
            'complete' => $state['complete'], 'released' => $released === '1', 'result' => 'ok']);

        return new JsonResponse($state, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
