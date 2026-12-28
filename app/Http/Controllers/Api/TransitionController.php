<?php

namespace App\Http\Controllers\Api;

use App\Access\RoleAssignments;
use App\Access\Transitions;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\ModuleInstance;
use App\Models\Transition;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Meldung zum Übertritt (#37; Architektur KONZEPT-IDENT IA11, `spec/v2/transition-report` und `transition-state`):
 * `PUT /api/v1/transitions/{transition}` und `GET` für den täglichen Abgleich, nur für Instanzen der Registry (Scope
 * `ident:transitions.report`). Unbekannte und fremde Übertritte und Organisationen erhalten dieselbe Antwort 404.
 *
 * Die Antwort nennt nur Nummer und Zustand. Fehler nennen nie gesendete Werte. Jede Meldung steht im Sicherheitsprotokoll
 * mit Instanz, Organisation, Kennung des Übertritts, Nummer und Ergebnis, nie mit Kennungen einzelner Kinder (UT7).
 */
final class TransitionController
{
    public const ACTION = 'ident.transition_report';

    public const MODULE = Transitions::MODULE;

    public const MAX_BYTES = 65536;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const LISTS = ['sending_organizations' => 100, 'classes' => 500, 'single_cases' => 200];

    public function __construct(private readonly Transitions $transitions) {}

    public function update(Request $request, string $transition, RoleAssignments $assignments): JsonResponse
    {
        $instance = $this->instance($request);
        $report = $this->read($request, $transition);
        if ($report === null) {
            $this->log($instance, 'invalid');

            throw new ProblemException(422, 'invalid_request', 'Die Meldung passt nicht zum Schema transition-report.');
        }
        if (! in_array($report['organization_id'], $this->organizations($instance), true)) {
            $this->log($instance, 'not_found');

            throw $this->notFound();
        }
        $result = $this->transitions->report($report, $assignments);
        if ($result === null) {
            $this->log($instance, 'not_found');

            throw $this->notFound();
        }
        $this->log($instance, $result['outcome'], $report);
        if ($result['transition'] === null) {
            throw new ProblemException(422, 'school_year_out_of_range', 'Für dieses Schuljahr lässt sich jetzt kein Übertritt eröffnen.');
        }
        if ($result['outcome'] === 'school_year') {
            throw new ProblemException(422, 'invalid_request', 'Das Schuljahr eines eröffneten Übertritts ist unveränderlich.');
        }

        return $this->state($result['transition'], $result['outcome'] === 'conflict' ? 409 : 200);
    }

    public function show(Request $request, string $transition): JsonResponse
    {
        $instance = $this->instance($request);
        $found = null;
        foreach (preg_match(self::UUID, $transition) === 1 ? $this->organizations($instance) : [] as $organizationId) {
            $found ??= $this->transitions->find($transition, $organizationId);
        }
        Log::info('ident.transition_state', ['instance' => $instance->id, 'result' => $found === null ? 'not_found' : 'ok']);

        return $this->state($found ?? throw $this->notFound());
    }

    private function instance(Request $request): ModuleInstance
    {
        $instance = AuthenticateInstance::of($request);
        if ($instance->module->module_key !== self::MODULE) {
            $this->log($instance, 'other_module');

            throw ProblemException::common(403, 'forbidden', 'Nur die Registry meldet Übertritte.');
        }
        if (! (bool) config('ident.transitions.enabled', false)) {
            throw ProblemException::common(503, 'service_unavailable', 'Meldungen zum Übertritt sind nicht eingeschaltet.');
        }
        $key = "ident-transitions:{$instance->id}";
        if (RateLimiter::tooManyAttempts($key, (int) config('ident.transitions.per_minute', 60))) {
            $this->log($instance, 'too_many');

            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Meldungen; später erneut versuchen.',
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, 60);

        return $instance;
    }

    /** @return list<string> */
    private function organizations(ModuleInstance $instance): array
    {
        return array_map(strtolower(...), $instance->organizationIds());
    }

    /**
     * Prüft die Meldung nach `spec/v2/transition-report`; null bei jeder Abweichung.
     *
     * @return array{transition_id: string, organization_id: string, school_year: int, state: string, sequence: int, sending_organizations: list<string>, classes: list<string>, single_cases: list<string>}|null
     */
    private function read(Request $request, string $id): ?array
    {
        $raw = (string) $request->getContent();
        $body = ! $request->isJson() || strlen($raw) > self::MAX_BYTES ? null : json_decode($raw, true, 4);
        $keys = ['transition_id', 'organization_id', 'school_year', 'state', 'sequence', ...array_keys(self::LISTS)];
        if (! is_array($body) || count($body) !== count($keys) || array_diff($keys, array_keys($body)) !== []
            || ! self::uuid($body['transition_id']) || $body['transition_id'] !== $id || ! self::uuid($body['organization_id'])
            || ! is_int($body['school_year']) || $body['school_year'] < 2020 || $body['school_year'] > 2100
            || ! in_array($body['state'], [Transition::OPEN, Transition::CLOSED], true)
            || ! is_int($body['sequence']) || $body['sequence'] < 1 || $body['sequence'] > 2147483647) {
            return null;
        }
        foreach (self::LISTS as $list => $max) {
            $ids = $body[$list];
            if (! is_array($ids) || ! array_is_list($ids) || count($ids) > $max || array_filter($ids, self::uuid(...)) !== $ids
                || count(array_unique($ids)) !== count($ids)) {
                return null;
            }
        }

        return ['transition_id' => $body['transition_id'], 'organization_id' => $body['organization_id'], 'school_year' => $body['school_year'],
            'state' => $body['state'], 'sequence' => $body['sequence'], 'sending_organizations' => $body['sending_organizations'],
            'classes' => $body['classes'], 'single_cases' => $body['single_cases']];
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    private function state(Transition $transition, int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'transition_id' => $transition->id,
            'organization_id' => strtolower($transition->organization_id),
            'state' => $transition->state,
            'sequence' => $transition->sequence,
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    private function notFound(): ProblemException
    {
        return ProblemException::common(404, 'not_found', 'Nicht gefunden.');
    }

    /** @param  array{transition_id: string, organization_id: string, sequence: int}|null  $report  erst nach der Prüfung der Zuordnung */
    private function log(ModuleInstance $instance, string $outcome, ?array $report = null): void
    {
        SecurityLog::step(self::ACTION, $report === null ? ['type' => 'module_instance', 'id' => (string) $instance->id] : ['type' => 'transition', 'id' => $report['transition_id']],
            in_array($outcome, ['accepted', 'unchanged'], true) ? 'ok' : 'denied', $report['organization_id'] ?? null,
            ['outcome' => $outcome] + ($report === null ? [] : ['sequence' => $report['sequence']]), null, new Actor('module', (string) $instance->id));
    }
}
