<?php

namespace App\Http\Controllers\Api;

use App\Access\AssignmentOrigin;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\ModuleInstance;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Herkunft einer Zuweisung (#36 T5, E53; Architektur KONZEPT-IDENT IA1, IA2, IA4, `spec/v2/access-assignment`):
 * `GET /api/v1/access/assignments/{id}?organization_id=…` mit dem Dienst-Token einer Instanz (Scope
 * `ident:access.assignments`). Das Modul kommt nur aus dem Token. Eine unbekannte Zuweisung, eine fremde Organisation
 * und eine Zuweisung, die das Modul nicht betrifft, erhalten dieselbe Antwort 404.
 *
 * Jeder Abruf steht im Sicherheitsprotokoll: Instanz, Organisation, Zuweisungs-ID und Ergebnis (IA4), ohne Konto und
 * ohne Rolle; abgewiesene Abrufe ebenso, über der Begrenzung höchstens ein Eintrag je Minute und Instanz.
 */
final class AccessAssignmentController
{
    public const ACTION = 'ident.access_assignment';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function __invoke(Request $request, AssignmentOrigin $origins, string $assignment): JsonResponse
    {
        $instance = AuthenticateInstance::of($request);
        $key = "ident-access-assignment:{$instance->id}";
        if (RateLimiter::tooManyAttempts($key, (int) config('ident.access_assignments.per_minute', 600))) {
            // nicht je Anfrage ins verkettete Protokoll: sonst liesse sich das Protokoll fluten
            if (RateLimiter::attempt("{$key}:logged", 1, fn () => true, 60)) {
                $this->log($instance, null, null, 'too_many');
            }

            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Abfragen; später erneut versuchen.',
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, 60);

        $organizationId = $request->query('organization_id');
        // genaue Schreibweise (E58): Ident schreibt IDs klein, der Core vergleicht zeichengenau
        if (! is_string($organizationId) || preg_match(self::UUID, $organizationId) !== 1 || preg_match(self::UUID, $assignment) !== 1) {
            $this->log($instance, null, null, 'invalid');

            throw new ProblemException(422, 'invalid_request', 'Zuweisung und Organisation als UUID in Kleinbuchstaben nötig.');
        }
        $known = in_array($organizationId, array_map('strtolower', $instance->organizationIds()), true);
        $origin = $known ? $origins->for($instance->module, $organizationId, $assignment) : null;
        if ($origin === null) {
            $this->log($instance, $known ? $organizationId : null, $assignment, 'not_found');

            throw ProblemException::common(404, 'not_found', 'Nicht gefunden.');
        }
        $this->log($instance, $organizationId, $assignment, 'ok');

        return new JsonResponse($origin, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    private function log(ModuleInstance $instance, ?string $organizationId, ?string $assignmentId, string $result): void
    {
        SecurityLog::step(self::ACTION, ['type' => 'module_instance', 'id' => (string) $instance->id],
            $result === 'ok' ? 'ok' : 'denied', $organizationId,
            array_filter(['module' => $instance->module->module_key, 'outcome' => $result, 'assignment_id' => $assignmentId]),
            null, new Actor('module', (string) $instance->id));
    }
}
