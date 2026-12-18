<?php

namespace App\Access;

use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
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
        $problems = AccessManifest::problems($access);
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
     */
    public function approve(ConnectedModule $module, string $fingerprint, string $operator): bool
    {
        $release = ModuleAccessManifest::query()->where('module_id', $module->id)->where('fingerprint', $fingerprint)->first();
        if ($release === null) {
            return false;
        }
        foreach (RoleAssignments::NEVER_FOR_SPECIAL as $role) {
            if (self::grantsSpecial($release->access, $role)) {
                throw new ProblemException(422, 'invalid_access_manifest',
                    "Diese Fassung gibt «{$role}» das Recht für den Halt bzw. die eingeschränkte Bearbeitung; das ist nie zulässig (A7, EA1).");
            }
        }
        // Freigabe und Verlust gemeinsam, Fassungen des Moduls gesperrt (zwei Instanzen; Auflage C2/C3)
        DB::transaction(function () use ($module, $release, $operator) {
            ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->lockForUpdate()->get();
            $before = $this->current($module)?->access;
            // auch eine früher schon freigegebene Fassung wird so wieder die wirksame (zuletzt freigegeben gilt)
            $release->forceFill(['approved_at' => Carbon::now(), 'approved_by' => $operator])->save();
            // wegfallende Rechte der eingeschränkten Bearbeitung gelten als Entzug (#102, EA7, Auflage C3)
            app(Staffing::class)->recordManifestChange($module->module_key, $before, $release->access);
        });

        return true;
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
     * Aktive Module mit freigegebenem Manifest: Modulschlüssel → Manifest.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $out = [];
        foreach (ConnectedModule::query()->active()->orderBy('module_key')->get() as $module) {
            $current = $this->current($module);
            if ($current !== null) {
                $out[$module->module_key] = $current->access;
            }
        }

        return $out;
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
        foreach (CustomRole::sources($role, []) as $source) {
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

    /** Version der Berechtigungskonfiguration des Moduls (R30): heute der Fingerabdruck der freigegebenen Fassung. */
    public function configurationVersion(ConnectedModule $module): ?string
    {
        return $this->current($module)?->fingerprint;
    }
}
