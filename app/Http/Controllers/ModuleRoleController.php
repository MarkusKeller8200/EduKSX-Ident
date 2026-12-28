<?php

namespace App\Http\Controllers;

use App\Access\ModulePeople;
use App\Access\ModuleRoles;
use App\Access\ModuleRoleSteps;
use App\Models\ModuleRoleStep;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use App\Zitadel\PasskeyLogin;
use EduKSX\Core\Federation\FederationFailed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Seite zum Bestätigen eines Schritts, den ein Modul angestossen hat (#183, KONZEPT-ROLLEN §8m VM7). Der erste Aufruf führt
 * zur Anmeldung mit Passkey, danach zeigt die Seite, was geschieht. Alle Angaben stammen aus Ident, nie aus dem Modul.
 *
 * Ein Cookie bindet Anmeldung, Seite und Bestätigung an denselben Browser; daraus folgt auch der Schutz des Formulars.
 */
final class ModuleRoleController
{
    public function __construct(private readonly ModuleRoleSteps $steps) {}

    public function show(Request $request, string $step): Response|RedirectResponse
    {
        $row = $this->find($step);
        if ($row === null) {
            return $this->page(['view' => 'gone'], 404);
        }
        if (! $row->open()) {
            return $this->result($row);
        }
        $browser = self::browser($request);
        if ($this->steps->isAuthenticated($row, $browser)) {
            return $this->summary($row, $browser);
        }
        $browser = PasskeyLogin::random();
        try {
            $url = $this->steps->login($row, $browser);
        } catch (FederationFailed) {
            return $this->page(['view' => 'login', 'problem' => 'failed', 'row' => $row], 503);
        }

        return redirect()->away($url, 303)->withCookie(self::cookie($request, $browser))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** Rückkehr vom Anmeldedienst. */
    public function callback(Request $request): Response|RedirectResponse
    {
        [$state, $code, $browser] = [$request->query('state'), $request->query('code'), self::browser($request)];
        $row = is_string($state) ? $this->steps->returning($state, $browser) : null;
        if ($row === null) {
            return $this->page(['view' => 'gone'], 404);
        }
        $problem = is_string($code) && $code !== '' ? $this->steps->authenticate($row, $code, $state, $browser) : 'failed';
        if ($problem !== null) {
            return $this->page(['view' => 'login', 'problem' => $problem, 'row' => $row], 403);
        }

        return redirect()->away(ModuleRoleSteps::address('module-role', $row), 303)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function decide(Request $request, string $step): Response|RedirectResponse
    {
        $row = $this->find($step);
        $browser = self::browser($request);
        $decision = $request->input('decision');
        $token = $request->input('token');
        if ($row === null) {
            return $this->page(['view' => 'gone'], 404);
        }
        if (! $row->open()) {
            return $this->result($row);
        }
        if (! $this->steps->isAuthenticated($row, $browser) || ! is_string($token) || ! hash_equals(self::formToken($row, $browser), $token) || ! in_array($decision, ['confirm', 'cancel'], true)) {
            return $this->page(['view' => 'login', 'problem' => 'failed', 'row' => $row], 403);
        }
        $row = $this->steps->decide($row, $browser, $decision === 'confirm');
        if ($row->outcome === null) {
            return $this->result($row);   // inzwischen abgelaufen
        }

        return redirect()->away(ModuleRoleSteps::returnUrl($row), 303)->withCookie(self::cookie($request, null))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function summary(ModuleRoleStep $row, string $browser): Response
    {
        $outcome = $this->steps->preview($row);
        if ($outcome === null) {
            return $this->result($row);
        }

        return $this->page(['view' => 'confirm', 'row' => $row, 'token' => self::formToken($row, $browser), 'request' => $outcome === 'requested',
            'school' => $row->organization->name, 'module' => self::moduleName($row), 'person' => $row->account->display_name ?? $row->account->email ?? 'Person ohne hinterlegten Namen',
            'role' => $row->role, 'abilities' => $this->abilities($row), 'until' => $row->until === null ? null : Carbon::createFromFormat('!Y-m-d', $row->until)?->format('d.m.Y'),
            'reason' => $row->reason === null ? null : RoleSuspension::REASONS[$row->reason] ?? null, 'title' => self::title($row->action), 'stays' => $row->action === ModuleRoles::REVOKE && $this->fromFunction($row)]);
    }

    /**
     * Was die Rolle an der Schule erlaubt, in den Worten des freigegebenen Manifests.
     *
     * @return list<string>
     */
    private function abilities(ModuleRoleStep $row): array
    {
        return app(ModulePeople::class)->scope($row->instance->module, $row->organization)?->labels($row->role) ?? [];
    }

    /** Hat die Person die Rolle auch aus ihrer Funktion? Dann bleibt sie nach dem Entziehen. */
    private function fromFunction(ModuleRoleStep $row): bool
    {
        $people = app(ModulePeople::class);
        $scope = $people->scope($row->instance->module, $row->organization);

        // eine gesperrte Zuweisung zählt nicht: Die Aussage wäre falsch und verriete die Sperre
        return $scope !== null && $row->account_id !== null
            && array_any($people->load($scope, [$row->account_id])[strtolower($row->account_id)]->fromFunctions[$row->role] ?? [], fn (RoleAssignment $a): bool => $a->state === RoleAssignment::ACTIVE);
    }

    private function result(ModuleRoleStep $row): Response
    {
        return $this->page(['view' => 'result', 'row' => $row, 'outcome' => $row->outcome ?? 'expired', 'back' => ModuleRoleSteps::returnUrl($row), 'module' => self::moduleName($row)],
            in_array($row->outcome, ['assigned', 'requested', 'revoked', 'suspended', 'resumed', 'cancelled'], true) ? 200 : 409);
    }

    private function find(string $step): ?ModuleRoleStep
    {
        return ModuleRoleStep::query()->with(['instance.module', 'organization', 'actor', 'account'])->whereKey(strtolower($step))->first();
    }

    public static function title(string $action): string
    {
        return match ($action) {
            ModuleRoles::ASSIGN => 'Rolle geben',
            ModuleRoles::REVOKE => 'Rolle entziehen',
            ModuleRoles::SUSPEND => 'Rolle aussetzen',
            default => 'Aussetzung aufheben',
        };
    }

    private static function moduleName(ModuleRoleStep $row): string
    {
        $name = $row->instance->module->manifest['name'] ?? null;

        return is_string($name) && $name !== '' ? mb_substr($name, 0, 100) : $row->instance->module->module_key;
    }

    private static function formToken(ModuleRoleStep $row, #[\SensitiveParameter] string $browser): string
    {
        return hash_hmac('sha256', 'module-role|form|'.$row->id, $browser);
    }

    /** Mit HTTPS an genau diese Adresse gebunden (`__Host-`): Keine andere Unterdomäne kann den Wert setzen. */
    private static function cookieName(Request $request): string
    {
        return ($request->isSecure() ? '__Host-' : '').'eduksx-rolle';
    }

    private static function browser(Request $request): string
    {
        $value = $request->cookies->get(self::cookieName($request));

        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $value) === 1 ? $value : '';
    }

    private static function cookie(Request $request, #[\SensitiveParameter] ?string $value): Cookie
    {
        return Cookie::create(self::cookieName($request), $value ?? '', $value === null ? 1 : Carbon::now()->addMinutes(ModuleRoleSteps::TTL_MINUTES), '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
    }

    /** @param  array<string, mixed>  $data */
    private function page(array $data, int $status = 200): Response
    {
        return response()->view('module-role', $data, $status)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
