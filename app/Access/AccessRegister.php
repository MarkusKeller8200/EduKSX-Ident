<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Instances\ActingAccount;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Register der Rechte (E24, #36; Architektur KONZEPT-IDENT IA7): Ident liest das Berechtigungsmanifest (Schema 2) aus
 * dem Abschnitt `access` des Steckbriefs, prüft es mit dem Baustein des Core und speichert jede neue Fassung mit ihrem
 * Fingerabdruck (F7). Wirksam ist nur die zuletzt freigegebene Fassung: Eine geänderte Fassung im Steckbrief gibt nie
 * von selbst frei (E74); der Plattformbetrieb gibt sie mit `ident:module approve-access` frei.
 *
 * Ein Modul ohne freigegebene Fassung erhält keine Funktionsrollen und weiterhin den Claim Version 1 (E32, Auflage A9).
 */
final class AccessRegister
{
    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    /** Kein Recht, sondern: Die Rolle ist neu als fachlich gekennzeichnet (E87, E88). */
    public const MARKED = 'neu als fachlich gekennzeichnet';

    /** Zuweisungen, die eine neue Fassung mit Rechten versorgen könnte. */
    private const LIVE = [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED];

    /**
     * Fassung aus dem Steckbrief im Register festhalten. Ungültige Manifeste werden nicht übernommen.
     *
     * @return list<string> Verstösse; leer = gespeichert oder schon bekannt bzw. kein Abschnitt `access`
     */
    public function record(ConnectedModule $module): array
    {
        $access = $module->manifest['access'] ?? null;
        if (! is_array($access)) {
            return [];
        }
        $problems = AssignableRoles::problems($access);
        if ($problems !== []) {
            return $problems;
        }
        ModuleAccessManifest::query()->firstOrCreate(
            ['module_id' => $module->id, 'fingerprint' => AccessManifest::fingerprint($access)],
            ['access' => $access],
        );

        return [];
    }

    /**
     * Fassung freigeben; danach gilt sie für Vergabe und Claim. Der Plattformbetrieb nennt den Fingerabdruck, den er
     * geprüft hat; nur genau diese Fassung wird frei. false, wenn es die Fassung nicht gibt.
     *
     * Abgewiesen wird eine Fassung, die `org_admin` oder `ict.system_admin` das Recht für den Halt oder die
     * eingeschränkte Bearbeitung gibt (Auflage A7/B1): Bestehende Zuweisungen erhielten es sonst ohne zweite Person.
     *
     * Gewinnt eine Plattformrolle geschützte Rechte ({@see platformGains()}), geht es nur mit {@see request()} und
     * {@see confirm()} (#173, KONZEPT-ROLLEN §8k FS9).
     */
    public function approve(ConnectedModule $module, string $fingerprint, string $operator): bool
    {
        $release = $this->find($module, $fingerprint);
        if ($release === null) {
            return false;
        }
        $this->assertAllowed($release);
        DB::transaction(function () use ($module, $release, $operator) {
            $this->lock($module);
            if ($this->platformGains($module, $release) !== []) {
                $this->refuse('Mit dieser Fassung gewinnt eine Plattformrolle geschützte Rechte oder ist neu als fachlich gekennzeichnet; das braucht einen Antrag und eine zweite Person des Betriebs (FS9).');
            }
            $this->publish($module, $release, $operator);
        });

        return true;
    }

    /** Antrag auf eine Fassung mit neuen Plattformrechten; er gibt noch nichts frei. */
    public function request(ConnectedModule $module, string $fingerprint, Account $by, string $operator): void
    {
        $this->step($module, $fingerprint, function (ModuleAccessManifest $release) use ($module, $by, $operator): void {
            ActingAccount::assert($by, 'invalid_access_manifest');
            $this->assertAllowed($release);
            if ($release->requested_at !== null) {
                $this->refuse('Für diese Fassung ist schon ein Antrag offen.');
            }
            $release->forceFill(['requested_by' => $by->id, 'requested_operator' => $operator, 'requested_at' => Carbon::now(),
                'requested_against' => $this->current($module)?->fingerprint])->save();
        });
    }

    /**
     * Zweite Person: anderes Konto und Kürzel, ohne eine Plattformrolle, die dadurch gewinnt.
     *
     * @return array{requested_by: string, requested_operator: ?string, roles: list<string>, marked: list<string>} für das Protokoll
     */
    public function confirm(ConnectedModule $module, string $fingerprint, Account $by, string $operator): array
    {
        return $this->step($module, $fingerprint, function (ModuleAccessManifest $release) use ($module, $by, $operator): array {
            ActingAccount::assert($by, 'invalid_access_manifest');
            $this->assertAllowed($release);
            if ($release->requested_at === null || $release->requested_at < Carbon::now()->subDays(self::REQUEST_DAYS)) {
                $this->refuse('Für diese Fassung ist kein Antrag offen.');
            }
            if ($release->requested_by === null) {
                $this->refuse('Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).');
            }
            if ($release->requested_against !== $this->current($module)?->fingerprint) {
                $this->refuse('Seit dem Antrag gilt eine andere Fassung; bitte ablehnen und neu beantragen.');
            }
            if ($by->id === $release->requested_by || OperatorLog::same($operator, $release->requested_operator)) {
                $this->refuse('Bestätigen muss eine zweite Person mit eigenem Konto und eigenem Kürzel (FS9).');
            }
            $gains = $this->platformGains($module, $release);
            $gaining = array_keys($gains);
            if (PlatformAssignment::query()->where('module_id', $module->id)->where('account_id', $by->id)->whereIn('role', $gaining)->whereIn('state', self::LIVE)->exists()) {
                $this->refuse('Dieses Konto hat eine Plattformrolle, die mit der Fassung Rechte gewinnt, und bestätigt sie darum nicht (FS9).');
            }
            $request = ['requested_by' => $release->requested_by, 'requested_operator' => $release->requested_operator, 'roles' => $gaining, 'marked' => self::marked($gains)];
            $this->publish($module, $release, $operator);

            return $request;
        });
    }

    public function reject(ConnectedModule $module, string $fingerprint): void
    {
        $this->step($module, $fingerprint, function (ModuleAccessManifest $release): void {
            if ($release->requested_at === null) {
                $this->refuse('Für diese Fassung ist kein Antrag offen.');
            }
            $release->forceFill(self::closed())->save();
        });
    }

    /** Verfallene Anträge leeren (täglich); gibt deren Anzahl zurück. */
    public function expire(): int
    {
        $expired = 0;
        foreach (ModuleAccessManifest::query()->where('requested_at', '<', Carbon::now()->subDays(self::REQUEST_DAYS))->get(['id', 'module_id', 'fingerprint', 'requested_at']) as $release) {
            if (ModuleAccessManifest::query()->whereKey($release->id)->where('requested_at', '<', Carbon::now()->subDays(self::REQUEST_DAYS))->update(self::closed()) > 0) {
                OperatorLog::record('planer', 'module.access_expired', null, ['module_id' => $release->module_id, 'fingerprint' => $release->fingerprint]);
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Geschützte Rechte (Freigabe, nicht `normal`, `sensitive`), die eine Plattformrolle gegenüber der wirksamen Fassung
     * gewinnt; auch, wenn ein bestehendes Recht so eingestuft oder sonst geändert wird. Eine Rolle, die es noch nicht gab
     * und die niemand hat, gewinnt nichts, weil ihre Vergabe selbst zwei Personen verlangt (E41). Eine fachliche vergibt
     * dagegen eine Person (E88): Sie zählt darum schon, wenn sie neu ein geschütztes Recht bringt, und eine bestehende
     * Rolle, wenn sie neu als fachlich gekennzeichnet ist (#177, FS9 b); dann steht {@see MARKED} in der Liste.
     *
     * @return array<string, list<string>>
     */
    public function platformGains(ConnectedModule $module, ModuleAccessManifest $release): array
    {
        $previous = $this->current($module);
        [$before, $after] = [ManifestRelease::snapshot($previous->access ?? []), ManifestRelease::snapshot($release->access)];
        $known = PlatformManifest::roles($previous->access ?? []);
        $held = PlatformAssignment::query()->where('module_id', $module->id)->whereIn('state', self::LIVE)->distinct()->pluck('role')->all();
        $light = array_diff(PlatformManifest::lightRoles($release->access), PlatformManifest::lightRoles($previous->access ?? []));
        $out = [];
        foreach (PlatformManifest::roles($release->access) as $role) {
            [$existing, $marked] = [in_array($role, $known, true) || in_array($role, $held, true), in_array($role, $light, true)];
            if (! $existing && ! $marked) {
                continue;
            }
            $gained = array_filter(array_keys(array_diff_assoc($after[$role] ?? [], $before[$role] ?? [])),
                fn (string $ability): bool => AccessConfigurations::isProtected($release->access, $ability));
            if ($gained !== [] || ($existing && $marked)) {
                $out[$role] = [...array_values($gained), ...($existing && $marked ? [self::MARKED] : [])];
            }
        }

        return $out;
    }

    /**
     * Rollen, die neu als fachlich gekennzeichnet sind, für das Protokoll (FS9 b).
     *
     * @param  array<string, list<string>>  $gains
     * @return list<string>
     */
    public static function marked(array $gains): array
    {
        return array_keys(array_filter($gains, fn (array $abilities): bool => in_array(self::MARKED, $abilities, true)));
    }

    private function find(ConnectedModule $module, string $fingerprint): ?ModuleAccessManifest
    {
        return ModuleAccessManifest::query()->where('module_id', $module->id)->where('fingerprint', $fingerprint)->first();
    }

    /** Fassungen des Moduls gesperrt (zwei Instanzen; Auflage C2/C3). */
    private function lock(ConnectedModule $module): void
    {
        ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * @template T
     *
     * @param  callable(ModuleAccessManifest): T  $step
     * @return T
     */
    private function step(ConnectedModule $module, string $fingerprint, callable $step): mixed
    {
        return DB::transaction(function () use ($module, $fingerprint, $step): mixed {
            $this->lock($module);

            return $step($this->find($module, $fingerprint) ?? $this->refuse('Diese Fassung kennt das Register nicht.'));
        });
    }

    /** @return array<string, null> */
    private static function closed(): array
    {
        return ['requested_by' => null, 'requested_operator' => null, 'requested_at' => null, 'requested_against' => null];
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_access_manifest', $message);
    }

    /** Auch eine früher erfasste Fassung muss den heutigen Regeln genügen, z. B. der Kennzeichnung der Zugangsrolle (#180). */
    private function assertAllowed(ModuleAccessManifest $release): void
    {
        $problems = AssignableRoles::problems($release->access);
        if ($problems !== []) {
            $this->refuse('Diese Fassung ist nicht mehr gültig: '.implode(' ', $problems));
        }
        foreach (RoleAssignments::NEVER_FOR_SPECIAL as $role) {
            if (self::grantsSpecial($release->access, $role)) {
                throw new ProblemException(422, 'invalid_access_manifest',
                    "Diese Fassung gibt «{$role}» das Recht für den Halt bzw. die eingeschränkte Bearbeitung; das ist nie zulässig (A7, EA1).");
            }
        }
    }

    /** Freigabe und Verlust gemeinsam, innerhalb der Transaktion und nach {@see lock()}. */
    private function publish(ConnectedModule $module, ModuleAccessManifest $release, string $operator): void
    {
        // auch eine früher schon freigegebene Fassung wird so wieder die wirksame (zuletzt freigegeben gilt); je
        // Organisation bleibt der bisherige Stand der Vorlage, bis die Schule freigibt (E74), Entzüge gelten sofort (C3)
        $previous = $this->current($module);
        app(AccessConfigurations::class)->switchManifest($module, $previous,
            fn () => $release->forceFill(['approved_at' => Carbon::now(), 'approved_by' => $operator, ...self::closed()])->save());
        $platform = [...PlatformManifest::roles($previous->access ?? []), ...PlatformManifest::roles($release->access)];
        if ($previous !== null && $previous->fingerprint !== $release->fingerprint && $platform !== []) {
            app(AccessChanges::class)->record(null, 'configuration', 'replaced', $release->fingerprint, [$module->module_key]);   // E62
        }
    }

    /** Zuletzt freigegebene Fassung oder null. */
    public function current(ConnectedModule $module): ?ModuleAccessManifest
    {
        return ModuleAccessManifest::query()->where('module_id', $module->id)->whereNotNull('approved_at')
            ->orderByDesc('approved_at')->orderByDesc('created_at')->first();
    }

    /**
     * Fassungen, die noch auf die Freigabe warten.
     *
     * @return list<ModuleAccessManifest>
     */
    public function pending(ConnectedModule $module): array
    {
        return array_values(ModuleAccessManifest::query()->where('module_id', $module->id)->whereNull('approved_at')
            ->orderBy('created_at')->get()->all());
    }

    /**
     * Gibt das Manifest der Funktionsrolle (über ihre Quellen) eine Modulrolle mit `access.audit.hold` oder
     * `*.restrict_processing` (HI4, EA1)?
     *
     * @param  array<string, mixed>  $access
     */
    public static function grantsSpecial(array $access, string $role): bool
    {
        $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
        $roles = is_array($access['roles'] ?? null) ? $access['roles'] : [];
        foreach (CustomRole::sources($role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
            foreach ((array) ($mapping[$source] ?? []) as $moduleRole) {
                foreach ((array) ($roles[$moduleRole] ?? []) as $ability) {
                    if ($ability === RoleAssignments::HOLD_ABILITY || (is_string($ability) && AccessManifest::restrictsProcessing($ability))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
