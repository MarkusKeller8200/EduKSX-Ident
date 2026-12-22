<?php

namespace App\Access;

use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\RoleClaim;
use Illuminate\Support\Facades\DB;

/**
 * Welche Scopes darf ein Dienst in einem Modul haben (#132)? Im Zweifel nein:
 *
 * - Der Scope trägt das Präfix des Moduls und steht in `scopes_offered` seines Steckbriefs.
 * - Das freigegebene Manifest führt mindestens ein Recht dazu (gleiche Ressource, gleiche `scope_action`), und jedes
 *   davon liegt im Kontext des Eintrags, lässt Dienste ausdrücklich zu (`actors`), ist weder `sensitive` noch
 *   `approval` und hat weder erhöhten Schutz (E77 j) noch die Schutzklasse `system`. Der Core prüft bei Diensten nur
 *   den Scope, darum genügt ein einziges unpassendes Recht zur Ablehnung. Ein frischer zweiter Faktor ist nur im Plattformkontext
 *   erlassen (E65).
 */
final class ServiceScopes
{
    public function __construct(private readonly AccessRegister $register) {}

    /**
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public function allowed(ConnectedModule $module, array $scopes, bool $platform): array
    {
        return array_values(array_filter($scopes, fn (string $scope): bool => $this->rights($module, $scope, $platform) !== null));
    }

    /**
     * Braucht einer der Scopes die Freigabe der ADV des Moduls (E36)? Alles ausser rein technischen Rechten.
     *
     * @param  list<string>  $scopes
     */
    public function needsRelease(ConnectedModule $module, array $scopes, bool $platform): bool
    {
        return $this->any($module, $scopes, $platform, fn (array $a): bool => ($a['category'] ?? null) !== 'technical');
    }

    /**
     * Gibt einer der Scopes ein privilegiertes Recht (API C1: höchstens 90 Tage)?
     *
     * @param  list<string>  $scopes
     */
    public function privileged(ConnectedModule $module, array $scopes, bool $platform): bool
    {
        return $this->any($module, $scopes, $platform, fn (array $a): bool => ($a['protection'] ?? null) !== 'normal');
    }

    /**
     * Wirkt der Eintrag nur dort, wo er soll? Eine Organisation muss dem Modul zugeordnet sein. Im Plattformkontext
     * muss das Modul genau eine Instanz haben: Das Token nennt keine, gälte also bei allen.
     */
    public function reaches(ConnectedModule $module, ?string $organizationId): bool
    {
        if ($organizationId === null) {
            return ModuleInstance::query()->where('module_id', $module->id)->count() === 1;
        }

        return DB::table('module_instance_organizations')->join('module_instances', 'module_instances.id', '=', 'module_instance_organizations.instance_id')
            ->where('module_instances.module_id', $module->id)->where('module_instance_organizations.organization_id', $organizationId)->exists();
    }

    /**
     * @param  list<string>  $scopes
     * @param  callable(array<string, mixed>): bool  $test
     */
    private function any(ConnectedModule $module, array $scopes, bool $platform, callable $test): bool
    {
        foreach ($scopes as $scope) {
            $rights = $this->rights($module, $scope, $platform);
            if ($rights === null || array_filter($rights, $test) !== []) {
                return true;   // unklar zählt streng
            }
        }

        return false;
    }

    /** @return non-empty-list<array<string, mixed>>|null Rechte hinter dem Scope; null, wenn ihn kein Dienst haben darf */
    private function rights(ConnectedModule $module, string $scope, bool $platform): ?array
    {
        $offered = $module->manifest['scopes_offered'] ?? null;
        if (! is_array($offered) || ! in_array($scope, $offered, true)
            || preg_match('/^([a-z][a-z0-9]{1,15}):([a-z][a-z0-9_]*)\.([a-z][a-z0-9_]*)$/', $scope, $m) !== 1 || $m[1] !== $module->module_key) {
            return null;
        }
        $access = $this->register->current($module)->access ?? [];
        $out = [];
        foreach (is_array($access['abilities'] ?? null) ? $access['abilities'] : [] as $name => $ability) {
            $resource = explode('.', (string) $name, 2)[0];
            if (! is_array($ability) || $resource !== $m[2] || ($ability['scope_action'] ?? null) !== $m[3]) {
                continue;
            }
            if ((AccessManifest::context($access, (string) $name) === 'platform') !== $platform || ($ability['protection'] ?? 'system') === 'system'
                || ! in_array(RoleClaim::SERVICE, (array) ($ability['actors'] ?? []), true) || ($ability['sensitive'] ?? true) !== false
                || ($ability['approval'] ?? true) !== false || AccessManifest::elevated($access, (string) $name)
                || (! $platform && ($ability['step_up'] ?? true) !== false)) {
                return null;
            }
            $out[] = $ability;
        }

        return $out === [] ? null : $out;
    }
}
