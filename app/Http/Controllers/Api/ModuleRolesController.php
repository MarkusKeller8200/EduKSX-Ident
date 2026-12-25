<?php

namespace App\Http\Controllers\Api;

use App\Access\AssignableRoles;
use App\Access\ModulePeople;
use App\Access\ModuleRoleDirectory;
use App\Access\ModuleRoles;
use App\Access\ModuleRoleSteps;
use App\Access\ModuleScope;
use App\Access\ModuleSessions;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\Account;
use App\Models\ModuleInstance;
use App\Models\ModuleRoleStep;
use App\Models\Organization;
use App\Models\RoleSuspension;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Rollen eines Moduls im Modul vergeben (#183; Architektur KONZEPT-ROLLEN §8m VM7, VM8), mit dem Dienst-Token einer Instanz
 * (Scope `ident:access.module_roles`). Modul und Schulen kommen nur aus dem Token.
 *
 * - `POST …/people`: Rollen der genannten Personen in diesem Modul, nur mit einer handelnden Person, die vergeben darf.
 *   `actor` ist eine Behauptung des Moduls: Ident antwortet nur, wenn es dieser Person hier eben erst Angaben für ein Token
 *   geliefert hat ({@see ModuleSessions}), und jede Änderung verlangt den Beleg der Person.
 * - `POST …/steps`: Schritt anstossen. Die Antwort ist immer gleich, auch wenn er nicht möglich ist; das zeigt erst die
 *   Bestätigungsseite der angemeldeten Person.
 * - `GET …/steps/{id}`: Ausgang, nur für die Instanz, die angestossen hat.
 */
final class ModuleRolesController
{
    public const ACTION = 'ident.module_role_access';

    public const MAX_SUBJECTS = 100;

    private const SUBJECT = '/^[^@\s]+$/Du';

    public function people(Request $request, ModulePeople $people, ModuleRoleDirectory $directory, ModuleSessions $sessions): JsonResponse
    {
        $instance = $this->admit($request, 'people');
        $body = $request->json()->all();
        $subjects = $body['subjects'] ?? null;
        if (array_diff(array_keys($body), ['organization_id', 'actor', 'subjects']) !== [] || ! self::isSubject($body['actor'] ?? null)
            || ! is_array($subjects) || ! array_is_list($subjects) || $subjects === [] || count($subjects) > self::MAX_SUBJECTS
            || array_filter($subjects, fn (mixed $s): bool => ! self::isSubject($s)) !== [] || count(array_unique($subjects)) !== count($subjects)) {
            $this->fail($instance, 'people', null, 'invalid', new ProblemException(422, 'invalid_request', 'Organisation (UUID), handelnde Person und 1 bis '.self::MAX_SUBJECTS.' verschiedene Personen nötig.'));
        }
        $scope = $this->scope($instance, $body['organization_id'] ?? null, $people, 'people');
        /** @var list<string> $subjects */
        $this->limitPeople($instance, $scope, array_values(array_unique([(string) $body['actor'], ...$subjects])));   // auch die behauptete handelnde Person zählt
        $ids = $this->accounts([(string) $body['actor'], ...$subjects]);
        $actor = $ids[(string) $body['actor']] ?? null;
        // ohne Nachweis der Sitzung (VM22 k) dieselbe Antwort wie ohne Recht, und zuerst geprüft: Auch die Antwortzeit verrät nicht, wer vergeben darf
        $recent = $actor !== null && $sessions->recent($actor, $scope);
        $data = $recent ? $directory->for($scope, $actor, array_combine($subjects, array_map(fn (string $s): ?string => $ids[$s] ?? null, $subjects))) : null;
        if ($data === null) {
            $this->fail($instance, 'people', $scope->organization->id, $recent ? 'no_right' : 'no_session', ProblemException::common(403, 'forbidden', 'Diese Person darf in diesem Modul keine Rollen vergeben.'), ['claimed_actor' => $actor]);
        }
        $this->log($instance, 'people', $scope->organization->id, 'ok', ['count' => count($subjects), 'claimed_actor' => $actor]);

        return self::json($data);
    }

    public function start(Request $request, ModulePeople $people, ModuleRoleSteps $steps): JsonResponse
    {
        $instance = $this->admit($request, 'step');
        $body = $request->json()->all();
        $action = $body['action'] ?? null;
        [$until, $reason, $role, $path] = [$body['until'] ?? null, $body['reason'] ?? null, $body['role'] ?? null, $body['return_path'] ?? null];
        $dated = in_array($action, [ModuleRoles::ASSIGN, ModuleRoles::SUSPEND], true);
        if (array_diff(array_keys($body), ['organization_id', 'actor', 'subject', 'role', 'action', 'until', 'reason', 'return_path']) !== []
            || ! self::isSubject($body['actor'] ?? null) || ! self::isSubject($body['subject'] ?? null) || ! in_array($action, ModuleRoles::ACTIONS, true)
            || ! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $role) !== 1
            || ($dated ? ! is_string($until) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) !== 1 : $until !== null)
            || ($action === ModuleRoles::SUSPEND ? ! is_string($reason) || ! isset(RoleSuspension::REASONS[$reason]) : $reason !== null)
            || ! is_string($path) || ! ModuleRoleSteps::isLocalPath($path)) {
            $this->fail($instance, 'step', null, 'invalid', new ProblemException(422, 'invalid_request', 'Angaben zum Schritt fehlen oder sind ungültig.'));
        }
        if (! $steps->configured()) {
            $this->fail($instance, 'step', null, 'unavailable', new ProblemException(503, 'service_unavailable', 'Die Bestätigungsseite ist nicht eingerichtet.'));
        }
        $scope = $this->scope($instance, $body['organization_id'] ?? null, $people, 'step');
        $ids = $this->accounts([(string) $body['actor'], (string) $body['subject']]);
        $step = $steps->start($instance, $scope->organization, $ids[(string) $body['actor']] ?? null, $ids[(string) $body['subject']] ?? null, (string) $action, $role, $until, $reason, $path);
        $this->log($instance, 'step', $scope->organization->id, 'ok', ['step' => $step->id]);

        return self::json(['id' => $step->id, 'url' => ModuleRoleSteps::address('module-role', $step), 'expires_at' => $step->expires_at->copy()->utc()->format('Y-m-d\TH:i:s\Z')], 201);
    }

    public function result(Request $request, string $step): JsonResponse
    {
        $instance = $this->admit($request, 'result');
        $row = ModuleRoleStep::query()->where('instance_id', $instance->id)->whereKey(strtolower($step))->first()
            ?? $this->fail($instance, 'result', null, 'not_found', ProblemException::common(404, 'not_found', 'Nicht gefunden.'));

        return self::json(['id' => $row->id, 'action' => $row->action, 'state' => $row->open() ? 'open' : 'done', 'outcome' => $row->open() ? null : $row->outcome ?? 'cancelled']);
    }

    /** Eingeschaltet und innerhalb der Grenze je Instanz und Minute? */
    private function admit(Request $request, string $call): ModuleInstance
    {
        $instance = AuthenticateInstance::of($request);
        if (! AssignableRoles::enabled()) {
            $this->fail($instance, $call, null, 'disabled', new ProblemException(503, 'service_unavailable', 'Die Vergabe im Modul ist nicht eingeschaltet.'));
        }
        $key = "ident-module-roles:{$instance->id}";
        if (RateLimiter::increment($key, 60) > max(1, (int) config('ident.module_roles.per_minute', 60))) {
            $this->tooMany($instance, $call, $key);
        }

        return $instance;
    }

    private function scope(ModuleInstance $instance, mixed $organizationId, ModulePeople $people, string $call): ModuleScope
    {
        $id = is_string($organizationId) && Str::isUuid($organizationId) ? strtolower($organizationId) : null;
        $organization = $id !== null && in_array($id, array_map('strtolower', $instance->organizationIds()), true) ? Organization::query()->whereKey($id)->first() : null;
        $scope = $organization === null ? null : $people->scope($instance->module, $organization);
        // fremde Schule, Modul ohne den Schlüssel und Schule ohne Freigabe: dieselbe Antwort
        if ($scope === null || ! AssignableRoles::shown($scope->manifest) || $scope->assignable() === []) {
            $this->fail($instance, $call, $organization?->id, 'not_found', ProblemException::common(404, 'not_found', 'Nicht gefunden.'));
        }

        return $scope;
    }

    /**
     * Verschiedene Personen je Instanz, Schule und Tag begrenzen: Ein übernommenes Modul soll nicht den ganzen Bestand
     * durchgehen können. Gemerkt werden nur Prüfwerte, bis zum nächsten Tag.
     *
     * @param  list<string>  $subjects
     */
    private function limitPeople(ModuleInstance $instance, ModuleScope $scope, array $subjects): void
    {
        $key = "ident-module-roles-people:{$instance->id}:{$scope->organization->id}:".now()->format('Ymd');
        $new = array_filter(array_map(fn (string $subject): string => $key.':'.hash_hmac('sha256', $subject, (string) config('app.key')), $subjects), fn (string $entry): bool => ! Cache::has($entry));
        if ($new === []) {
            return;   // heute schon gezählt
        }
        // zuerst zählen, dann prüfen: So hilft auch gleichzeitiges Abfragen nicht über die Grenze
        if (RateLimiter::increment($key, 86400, count($new)) > max(self::MAX_SUBJECTS + 1, (int) config('ident.module_roles.people_per_day', 1000))) {
            RateLimiter::decrement($key, 86400, count($new));
            $this->tooMany($instance, 'people', $key);
        }
        foreach ($new as $entry) {
            Cache::put($entry, 1, 86400);
        }
    }

    /** Über der Grenze höchstens ein Eintrag je Minute und Instanz: Sonst liesse sich das Protokoll fluten. */
    private function tooMany(ModuleInstance $instance, string $call, string $key): never
    {
        if (RateLimiter::attempt("ident-module-roles-logged:{$instance->id}", 1, fn () => true, 60)) {
            $this->log($instance, $call, null, 'too_many');
        }

        throw ProblemException::common(429, 'too_many_requests', 'Zu viele Abfragen; später erneut versuchen.', ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
    }

    /**
     * @param  list<string>  $subjects
     * @return array<string, string> Kennung → Konto-ID
     */
    private function accounts(array $subjects): array
    {
        /** @var array<string, string> */
        return Account::query()->where('issuer', (string) config('ident.issuer'))->whereIn('subject', $subjects)->pluck('id', 'subject')->all();
    }

    private static function isSubject(mixed $value): bool
    {
        return is_string($value) && mb_strlen($value) <= 255 && preg_match(self::SUBJECT, $value) === 1;
    }

    /** @param  array<string, mixed>  $details */
    private function fail(ModuleInstance $instance, string $call, ?string $organizationId, string $outcome, ProblemException $e, array $details = []): never
    {
        $this->log($instance, $call, $organizationId, $outcome, $details);

        throw $e;
    }

    /**
     * Protokoll je Abruf ohne die abgefragten Personen (VM8, VM14).
     *
     * @param  array<string, mixed>  $details
     */
    private function log(ModuleInstance $instance, string $call, ?string $organizationId, string $outcome, array $details = []): void
    {
        SecurityLog::step(self::ACTION, ['type' => 'module_instance', 'id' => $instance->id], $outcome === 'ok' ? 'ok' : 'denied', $organizationId,
            array_filter(['module' => $instance->module->module_key, 'call' => $call, 'outcome' => $outcome, ...$details]), null, new Actor('module', $instance->id));
    }

    /** @param  array<string, mixed>  $data */
    private static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
