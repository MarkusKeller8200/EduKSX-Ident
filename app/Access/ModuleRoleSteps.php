<?php

namespace App\Access;

use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\ModuleRoleStep;
use App\Models\Organization;
use App\Zitadel\PasskeyLogin;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bestätigung eines angestossenen Schritts durch die handelnde Person selbst (#183, KONZEPT-ROLLEN §8m VM7): neue Anmeldung
 * mit Passkey, Angaben aus Ident zeigen, bestätigen oder abbrechen. Ein Modul allein bewirkt nichts.
 *
 * Bindung: Der Vorgang gehört einer Instanz und nennt die handelnde Person; bestätigen kann ihn nur sie, im Browser, in dem
 * sie sich dafür angemeldet hat. Ident merkt sich davon nur Prüfwerte. Weil der Vorgang 10 Minuten gilt und die Anmeldung
 * erst danach beginnt, ist auch der Beleg nie älter.
 */
final class ModuleRoleSteps
{
    public const TTL_MINUTES = 10;

    public function __construct(private readonly ModuleRoles $roles, private readonly PasskeyLogin $login) {}

    public function configured(): bool
    {
        return $this->login->configured();
    }

    /** Nur ein Pfad im Modul: nie eine andere Adresse, auch nicht über `//`, `\` oder Steuerzeichen. */
    public static function isLocalPath(string $path): bool
    {
        return strlen($path) <= 500 && preg_match('#^/(?!/)[A-Za-z0-9/_.~%?=&:,;+-]*$#D', $path) === 1;
    }

    public function start(ModuleInstance $instance, Organization $organization, ?string $actorId, ?string $accountId, string $action, string $role, ?string $until, ?string $reason, string $returnPath): ModuleRoleStep
    {
        return ModuleRoleStep::query()->create(['instance_id' => $instance->id, 'organization_id' => $organization->id, 'actor_id' => $actorId, 'account_id' => $accountId,
            'action' => $action, 'role' => $role, 'until' => $until, 'reason' => $reason, 'return_path' => $returnPath, 'expires_at' => Carbon::now()->addMinutes(self::TTL_MINUTES)]);
    }

    /** Anmeldung beginnen; eine frühere für diesen Vorgang gilt danach nicht mehr. Gibt die Adresse des Anmeldedienstes zurück. */
    public function login(ModuleRoleStep $step, #[\SensitiveParameter] string $browser): string
    {
        $state = PasskeyLogin::random();
        $url = $this->login->url($state, $browser, self::address('module-role.callback'));
        $step->forceFill(['state_hash' => hash('sha256', $state), 'browser_hash' => hash('sha256', $browser), 'login_started_at' => Carbon::now(), 'authenticated_at' => null])->save();

        return $url;
    }

    /** Offener Vorgang zu einer laufenden Anmeldung in diesem Browser. Der Zustand gilt einmal, auch wenn sie danach scheitert. */
    public function returning(#[\SensitiveParameter] string $state, #[\SensitiveParameter] string $browser): ?ModuleRoleStep
    {
        return DB::transaction(function () use ($state, $browser): ?ModuleRoleStep {
            $step = ModuleRoleStep::query()->where('state_hash', hash('sha256', $state))->lockForUpdate()->first();
            if ($step === null || ! self::sameBrowser($step, $browser)) {
                return null;
            }
            $step->forceFill(['state_hash' => null])->save();

            return $step->open() ? $step : null;
        });
    }

    /**
     * Rückkehr vom Anmeldedienst: Beleg prüfen und die angemeldete Person mit der genannten vergleichen.
     *
     * @return ?string null bei Erfolg, sonst `passkey` (kein Beleg), `person` (anderes Konto) oder `failed`
     */
    public function authenticate(ModuleRoleStep $step, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $browser): ?string
    {
        try {
            $subject = $this->login->subject($code, $state, $browser, self::address('module-role.callback'), $step->login_started_at?->getTimestamp() ?? PHP_INT_MAX);
        } catch (FederationFailed $e) {
            $this->denied($step, $e->reason);

            return $e->reason === 'factor_missing' ? 'passkey' : 'failed';
        }
        $account = Account::query()->where('issuer', (string) config('ident.issuer'))->where('subject', $subject)->first();
        if ($account === null || $account->id !== $step->actor_id) {
            $this->denied($step, 'other_person');

            return 'person';
        }
        $step->forceFill(['authenticated_at' => Carbon::now()])->save();

        return null;
    }

    /** Hat sich die handelnde Person in diesem Browser für diesen Vorgang angemeldet? */
    public function isAuthenticated(ModuleRoleStep $step, #[\SensitiveParameter] string $browser): bool
    {
        return $step->open() && $step->authenticated_at !== null && self::sameBrowser($step, $browser);
    }

    /** Was bestätigt würde: `requested` statt `assigned` bzw. `suspended`, wenn eine zweite Person nötig ist. Null: nicht möglich, der Vorgang ist damit erledigt. */
    public function preview(ModuleRoleStep $step): ?string
    {
        try {
            [$module, $actor, $person] = $this->parts($step);

            return $this->roles->preview($step->action, $module, $step->organization, $actor, $person, $step->role, $step->until, $step->reason);
        } catch (ModuleRoleRefused $e) {
            ModuleRoleStep::query()->whereKey($step->id)->whereNull('outcome')->update(['outcome' => $e->outcome]);   // nie über einen inzwischen bestätigten Ausgang
            $step->refresh();

            return null;
        }
    }

    /** Bestätigen oder abbrechen. Alle Regeln gelten im Augenblick der Bestätigung neu. */
    public function decide(ModuleRoleStep $step, #[\SensitiveParameter] string $browser, bool $confirm): ModuleRoleStep
    {
        return DB::transaction(function () use ($step, $browser, $confirm): ModuleRoleStep {
            $step = ModuleRoleStep::query()->whereKey($step->id)->lockForUpdate()->firstOrFail();
            if (! $this->isAuthenticated($step, $browser)) {
                return $step;
            }
            try {
                [$module, $actor, $person] = $this->parts($step);
                $outcome = $confirm ? $this->roles->perform($step->action, $module, $step->organization, $actor, $person, $step->role, $step->until, $step->reason, $step->id) : 'cancelled';
            } catch (ModuleRoleRefused $e) {
                $outcome = $e->outcome;
            }
            $step->forceFill(['outcome' => $outcome, 'browser_hash' => null])->save();

            return $step;
        }, 3);   // PostgreSQL darf bei gleichzeitigen Änderungen einmal abbrechen
    }

    /** Adresse dieser Seiten immer aus der Einstellung, nie aus der Kopfzeile der Anfrage. */
    public static function address(string $route, ?ModuleRoleStep $step = null): string
    {
        return rtrim((string) config('app.url'), '/').route($route, $step === null ? [] : ['step' => $step->id], false);
    }

    /** Adresse im Modul, nur aus dem Verzeichnis und dem geprüften Pfad; das Modul holt den Ausgang selbst ab. */
    public static function returnUrl(ModuleRoleStep $step): string
    {
        $base = rtrim($step->instance->base_url ?? $step->instance->module->base_url, '/');

        return $base.$step->return_path.(str_contains($step->return_path, '?') ? '&' : '?').'ident_step='.$step->id;
    }

    /**
     * @return array{0: ConnectedModule, 1: Account, 2: Account}
     */
    private function parts(ModuleRoleStep $step): array
    {
        $instance = $step->instance;
        // die Instanz muss die Schule auch jetzt noch führen
        if (! AssignableRoles::enabled() || ! in_array(strtolower($step->organization_id), array_map('strtolower', $instance->organizationIds()), true)) {
            throw new ModuleRoleRefused(ModuleRoleRefused::UNAVAILABLE, 'module_unavailable', 'Das Modul ist an dieser Schule nicht verfügbar.');
        }
        if ($step->actor === null || $step->account === null) {
            throw new ModuleRoleRefused(ModuleRoleRefused::NOT_POSSIBLE, 'unknown_account', 'Konto unbekannt.');
        }

        return [$instance->module, $step->actor, $step->account];
    }

    private static function sameBrowser(ModuleRoleStep $step, #[\SensitiveParameter] string $browser): bool
    {
        return $browser !== '' && $step->browser_hash !== null && hash_equals($step->browser_hash, hash('sha256', $browser));
    }

    private function denied(ModuleRoleStep $step, string $cause): void
    {
        SecurityLog::step('ident.module_role_refused', $step->actor_id === null ? null : ['type' => 'account', 'id' => $step->actor_id], 'denied', $step->organization_id,
            ['module' => $step->instance->module->module_key, 'step' => $step->id, 'cause' => 'login_'.$cause], null, Actor::system());
    }
}
