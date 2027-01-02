<?php

namespace App\Portal;

use App\Access\OrganizationAccess;
use App\Access\RoleAssignments;
use App\Models\ConnectedModule;
use App\Models\OrganizationRole;
use DateTimeImmutable;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRules;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Access\ScopeTypes;

/** Funktionsrollen einer Organisation für die Anzeige: Bezeichnungen, Auswahl und was eine Rolle in welchem Modul gibt. */
final class PortalRoles
{
    /** Lernende und Eltern verwaltet das Portal nicht (EL7, KONZEPT-ROLLEN §7). */
    public const EXCLUDED_AREAS = ['pupil', 'parent'];

    /** Geltungsbereiche, die sich hier wählen lassen; `pupil` und `relation` bleiben gesperrt. */
    public const SCOPES = ['organization', 'site', 'unit', 'level', 'class', 'group', 'subject', 'course'];

    /** @var array<string, array<string, OrganizationRole>> */
    private array $own = [];

    public function __construct(private readonly RoleAssignments $assignments, private readonly OrganizationAccess $access) {}

    /** @return array<string, OrganizationRole> eigene Rollen nach Schlüssel, auch archivierte */
    public function own(string $organizationId): array
    {
        return $this->own[$organizationId] ??= OrganizationRole::query()->where('organization_id', $organizationId)->orderBy('name')->get()->keyBy('role_key')->all();
    }

    public function label(string $role, string $organizationId): string
    {
        return RoleCatalog::has($role) ? RoleCatalog::get($role)['label'] : ($this->own($organizationId)[$role]->name ?? $role);
    }

    /** Lässt sich die Rolle im Portal vergeben? */
    public function offered(string $role, string $organizationId): bool
    {
        if (RoleCatalog::isCustomKey($role)) {
            $own = $this->own($organizationId)[$role] ?? null;

            return $own !== null && $own->archived_at === null && ! in_array(explode('.', $role)[1] ?? '', self::EXCLUDED_AREAS, true);
        }

        return RoleCatalog::isAssignable($role) && ! in_array(RoleCatalog::area($role), self::EXCLUDED_AREAS, true) && $this->scopes($role) !== [];
    }

    /**
     * Auswahl für die Vergabe, gruppiert nach Bereich.
     *
     * @return list<array{key: string, label: string, area: string, second_person: bool, basis: bool, expiry: bool, scopes: list<string>}>
     */
    public function options(string $organizationId): array
    {
        $out = [];
        $parents = $this->access->roles($organizationId);
        foreach ([...RoleCatalog::assignable(), ...array_keys($this->own($organizationId))] as $role) {
            if (! $this->offered($role, $organizationId)) {
                continue;
            }
            $base = CustomRole::base($role, $parents) ?? $role;   // eigene Rollen erben die Pflicht zum Enddatum
            $out[] = ['key' => $role, 'label' => $this->label($role, $organizationId), 'area' => self::area($role),
                'second_person' => $this->assignments->needsSecondPerson($role, $organizationId), 'basis' => RoleCatalog::basisRequired($role),
                'expiry' => AssignmentRules::problems($this->probe($base, 'organization', null)) !== AssignmentRules::problems($this->probe($base, 'organization', new DateTimeImmutable('@86400'))),
                'scopes' => $this->scopes($role)];
        }

        return $out;
    }

    /**
     * Rollen, die sich bei einer einzelnen Einladung vormerken lassen (#257, EL2): weder privilegiert noch sensibel, ohne zweite
     * Person, für die ganze Schule und ohne Grundlage oder Enddatum, die erst mit der Person feststehen.
     *
     * @return list<array{key: string, label: string, area: string}>
     */
    public function notable(string $organizationId): array
    {
        return array_values(array_map(fn (array $o): array => ['key' => $o['key'], 'label' => $o['label'], 'area' => $o['area']], array_filter($this->options($organizationId),
            fn (array $o): bool => ! $o['second_person'] && ! $o['basis'] && ! $o['expiry'] && in_array('organization', $o['scopes'], true) && ! $this->assignments->privileged($o['key'], $organizationId))));
    }

    public function isNotable(string $role, string $organizationId): bool
    {
        return in_array($role, array_column($this->notable($organizationId), 'key'), true);
    }

    /** @return array<string, string> Typ → Bezeichnung */
    public static function scopeLabels(): array
    {
        return array_combine(self::SCOPES, array_map(fn (string $type): string => $type === 'organization' ? 'Ganze Schule' : ScopeTypes::label($type), self::SCOPES));
    }

    public static function area(string $role): string
    {
        $area = RoleCatalog::isCustomKey($role) ? (explode('.', $role)[1] ?? '') : RoleCatalog::area($role);

        return $area !== null && RoleCatalog::has($area) ? RoleCatalog::get($area)['label'] : 'Schulübergreifend';
    }

    /**
     * Was die Rolle in den Modulen gibt, nach der Zuordnung der Schule.
     *
     * @return list<array{module: string, roles: list<string>, rights: list<string>}>
     */
    public function effects(string $role, string $organizationId): array
    {
        $out = [];
        $names = $this->modules();
        foreach ($this->access->all($organizationId) as $module => $access) {
            $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
            $given = [];
            foreach (CustomRole::sources($role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
                $given = [...$given, ...array_map(strval(...), (array) ($mapping[$source] ?? []))];
            }
            $given = array_values(array_unique($given));
            if ($given !== []) {
                $out[] = ['module' => $names[$module] ?? $module, 'roles' => $given, 'rights' => self::rightsOf($access, $given)];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $access
     * @param  list<string>  $moduleRoles
     * @return list<string> Bezeichnungen der Rechte
     */
    public static function rightsOf(array $access, array $moduleRoles): array
    {
        $out = [];
        foreach ($moduleRoles as $moduleRole) {
            foreach ((array) ($access['roles'][$moduleRole] ?? []) as $ability) {
                $definition = $access['abilities'][$ability] ?? null;
                $out[(string) $ability] = is_array($definition) && is_string($definition['label'] ?? null) ? $definition['label'] : (string) $ability;
            }
        }

        return array_values($out);
    }

    /** @return array<string, string> Modulschlüssel → Name aus dem Steckbrief */
    public function modules(): array
    {
        return ConnectedModule::query()->active()->get()->mapWithKeys(fn (ConnectedModule $m): array => [(string) $m->module_key => self::moduleName($m)])->all();
    }

    public static function moduleName(ConnectedModule $module): string
    {
        $name = $module->manifest['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : 'EduKSX-'.ucfirst((string) $module->module_key);
    }

    /** @return list<string> */
    private function scopes(string $role): array
    {
        if (RoleCatalog::isCustomKey($role)) {
            return self::SCOPES;
        }

        return array_values(array_filter(self::SCOPES, fn (string $type): bool => AssignmentRules::problems($this->probe($role, $type, new DateTimeImmutable('@86400'))) === []));
    }

    private function probe(string $role, string $scope, ?DateTimeImmutable $until): Assignment
    {
        $id = '00000000-0000-7000-8000-000000000000';

        return new Assignment(Assignment::PERSON, 'probe', $id, $role, [], [$scope => $id], new DateTimeImmutable('@0'), $until, 'probe');
    }
}
