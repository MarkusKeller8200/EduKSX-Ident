<?php

namespace App\Access;

use App\Instances\AccountForms;
use App\Models\AccessConfiguration;
use App\Models\ConnectedModule;
use App\Models\OrganizationRole;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\RoleMapping;

/**
 * Was für eine Organisation in einem Modul gilt (#36 T6; Rollenkonzept «Anpassung durch die Schule», R2, R11, R29, E74):
 * das vom Plattformbetrieb freigegebene Manifest, dazu die eigenen Rollen und die veröffentlichte Zuordnung der Schule.
 * Vergabe, Claim, Herkunft, Besetzung und Sperrstand lesen alle hier, damit sie dieselbe Entscheidung treffen (R44).
 *
 * - Gibt ein Update einer Funktionsrolle in der Vorlage eine weitere Modulrolle oder einer Grundrolle eine andere
 *   Elternrolle, wartet das auf die Freigabe der Schule (E74). Entferntes ist sofort weg.
 * - Ein neues Recht INNERHALB einer Modulrolle hält der Core im Modul zurück: Der Claim nennt nur die Modulrolle, den
 *   freigegebenen Stand dazu liefert Ident mit dem Sperrstand (#166, KONZEPT-ROLLEN §8k; {@see released()}). Für die Frage «sensibel?» zählt darum immer das ganze freigegebene Manifest.
 * - Die Zugangsrolle des Moduls ({@see AccessRole}) gilt nur, wo die Schule sie eigens freigegeben hat (#161, GR3).
 * - Die eingeschränkte Bearbeitung und der Halt gehen nie an `org_admin` und `ict.system_admin` oder eine davon
 *   abgeleitete Rolle, auch nicht, wenn eine Modulrolle das Recht erst mit einem Update erhält (A7, E84 f).
 */
final class OrganizationAccess
{
    /** @var ?array<string, mixed> Zwischenspeicher, nur innerhalb von {@see remembering()} */
    private ?array $memo = null;

    public function __construct(private readonly AccessRegister $register) {}

    /**
     * Für eine Anzeige mit vielen Zeilen: Manifeste, Freigaben und eigene Rollen nur einmal lesen. Nie um einen Schritt, der
     * etwas ändert: Dort zählt immer der jetzige Stand.
     *
     * @template T
     *
     * @param  callable(): T  $view
     * @return T
     */
    public function remembering(callable $view): mixed
    {
        $this->memo = [];
        try {
            return $view();
        } finally {
            $this->memo = null;
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function once(string $key, callable $read): mixed
    {
        if ($this->memo === null) {
            return $read();
        }
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $read();
        }

        return $this->memo[$key];
    }

    /**
     * Funktionsrollen, die in einem Modul Rollen vergeben dürfen (#183, VM4), je Modul. Dieses Recht steht in keinem Manifest.
     *
     * @return array<string, list<string>>
     */
    public function granters(string $organizationId): array
    {
        return $this->once("granters|{$organizationId}", function () use ($organizationId): array {
            $out = [];
            foreach (ConnectedModule::query()->active()->orderBy('module_key')->get() as $module) {
                $manifest = $this->register->current($module)?->access;
                if ($manifest !== null) {
                    $out[$module->module_key] = AssignableRoles::granters($manifest, self::usable($module, $this->published($module, $organizationId)));
                }
            }

            return $out;
        });
    }

    /**
     * Manifest, wie es für die Organisation gilt; null ohne freigegebene Fassung.
     *
     * @return array<string, mixed>|null
     */
    public function for(ConnectedModule $module, string $organizationId): ?array
    {
        return $this->snapshot($module, $organizationId)['access'] ?? null;
    }

    /**
     * Inhalt und Version aus demselben Lesevorgang: Wer beides ausgibt (Claim, Herkunft), nimmt sie nur von hier, sonst
     * trüge ein Token bei einer gleichzeitigen Veröffentlichung alte Rollen mit der neuen Version (E56).
     *
     * `released` ist der freigegebene Stand der Rechte zu genau dieser Version (#166, FS2).
     *
     * `assignable` sind die Rollen, die die Schule für die Vergabe im Modul freigegeben hat (#183, VM19).
     *
     * @return array{access: array<string, mixed>, version: string, released: array<string, array<string, string>>, assignable: list<string>}|null
     */
    public function snapshot(ConnectedModule $module, string $organizationId): ?array
    {
        $manifest = $this->register->current($module);
        if ($manifest === null) {
            return null;
        }
        $published = self::usable($module, $this->published($module, $organizationId));

        $roles = $this->roles($organizationId);

        return ['access' => self::withoutTransition(self::apply($manifest->access, $published, $roles), $module, $roles),
            'version' => $published === null ? $manifest->fingerprint : self::versionOf($manifest->access, $manifest->fingerprint, $published),
            'released' => self::released($manifest->access, $published), 'assignable' => AssignableRoles::released($manifest->access, $published)];
    }

    /**
     * Alle aktiven Module mit freigegebenem Manifest: Modulschlüssel → Manifest der Organisation.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(string $organizationId): array
    {
        return $this->once("all|{$organizationId}", function () use ($organizationId): array {
            $roles = $this->roles($organizationId);
            $out = [];
            foreach (ConnectedModule::query()->active()->orderBy('module_key')->get() as $module) {
                $manifest = $this->register->current($module)?->access;
                if ($manifest !== null) {
                    $out[$module->module_key] = self::withoutTransition(self::apply($manifest, $this->published($module, $organizationId), $roles), $module, $roles);
                }
            }

            return $out;
        });
    }

    /**
     * Version der Berechtigungskonfiguration (R30, E56): Fingerabdruck des Manifests, solange die Vorlage gilt und alles
     * darin freigegeben ist; sonst ein eigener Wert je veröffentlichter Version. Sie ändert sich mit jeder Freigabe, auch
     * wenn nur Rechte innerhalb einer Modulrolle dazukommen (#166, FS3).
     */
    public function version(ConnectedModule $module, string $organizationId): ?string
    {
        return $this->snapshot($module, $organizationId)['version'] ?? null;
    }

    /** @param  array<string, mixed>  $manifest */
    public static function versionOf(array $manifest, string $fingerprint, AccessConfiguration $published): string
    {
        $access = self::apply($manifest, $published, []);
        if (($published->access_release['for'] ?? []) !== [] || ($published->assignable_release['roles'] ?? []) !== []) {
            return hash('sha256', $fingerprint.'|'.$published->id);   // auch, wenn nur eine eigene Rolle (#161) oder die Vergabe im Modul (#183, VM19) freigegeben ist
        }
        $same = RoleMapping::fingerprint($access['function_roles']) === RoleMapping::fingerprint(self::apply($manifest, null, [])['function_roles'])
            && CustomRole::cut($access) === []
            && self::released($manifest, $published) === self::released($manifest, null);

        return $same ? $fingerprint : hash('sha256', $fingerprint.'|'.$published->id);
    }

    /**
     * Freigegebener Stand der Schule: Modulrolle → Recht → Fingerabdruck, wie ihn der Core lokal führt (#166, FS1).
     * Ohne Plattformrollen, die keine Schule freigibt (FS9). Ohne veröffentlichte Version gilt die Vorlage, also
     * alles: der erste Stand der Schule. Vor jeder neuen Fassung hält {@see AccessConfigurations::switchManifest()} ihn fest.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, array<string, string>>
     */
    public static function released(array $manifest, ?AccessConfiguration $published): array
    {
        $stand = array_diff_key($published->released ?? ManifestRelease::snapshot($manifest), array_flip(PlatformManifest::roles($manifest)));

        return self::sorted(array_filter($stand, fn (string $group): bool => ! str_starts_with($group, '@'), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Genehmigte Fassung der Plattformrollen, gleicher Aufbau (#166, FS9).
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, array<string, string>>
     */
    public static function releasedPlatform(array $manifest): array
    {
        return self::sorted(array_intersect_key(ManifestRelease::snapshot($manifest), array_flip(PlatformManifest::roles($manifest))));
    }

    /**
     * @param  array<string, array<string, string>>  $stand
     * @return array<string, array<string, string>>
     */
    private static function sorted(array $stand): array
    {
        ksort($stand);

        return array_map(function (array $abilities): array {
            ksort($abilities);

            return $abilities;
        }, $stand);
    }

    /**
     * Seit wann die Zuordnungen des Moduls in der Organisation gelten, soweit keine zweite Person sie bestätigt hat (#168,
     * MX22): Bis zum ersten festgehaltenen Stand gilt die Vorlage des Moduls, die niemand bestätigt. Jede spätere Änderung, mit der eine Rolle ein geschütztes Recht
     * gewinnt, ist bestätigt (R15) und verschiebt den Tag nicht. Ohne festgehaltenen Stand zählt der jetzige Zeitpunkt.
     */
    public function mappedSince(ConnectedModule $module, string $organizationId, DateTimeImmutable $now): DateTimeImmutable
    {
        $first = AccessConfiguration::query()->where('organization_id', strtolower($organizationId))->where('module_id', $module->id)
            ->whereNotNull('published_at')->orderBy('version')->first(['base_version', 'published_at']);

        return match (true) {
            $first?->published_at === null => $now,
            $first->base_version > 0 => new DateTimeImmutable('@0'),   // der erste Stand ist nach der Frist gelöscht
            default => $first->published_at->toDateTimeImmutable(),
        };
    }

    public function published(ConnectedModule $module, string $organizationId): ?AccessConfiguration
    {
        return AccessConfiguration::query()->where('organization_id', strtolower($organizationId))->where('module_id', $module->id)
            ->where('state', AccessConfiguration::PUBLISHED)->first();
    }

    /**
     * Freigegebene Version, wie sie für die Vergabe im Modul zählt: Führt das Modul die Schule nicht beim Konto, gilt keine
     * Freigabe der Vergabe (#183, VM8), auch wenn die gespeicherte Version noch eine nennt.
     */
    public static function usable(ConnectedModule $module, ?AccessConfiguration $published): ?AccessConfiguration
    {
        if ($published === null || $published->assignable_release === null || AccountForms::knowsSchool($module)) {
            return $published;
        }

        return (clone $published)->forceFill(['assignable_release' => null]);
    }

    /**
     * Eigene, nicht archivierte Rollen der Organisation → Elternrolle.
     *
     * @return array<string, string>
     */
    public function roles(string $organizationId): array
    {
        return $this->once("roles|{$organizationId}", function () use ($organizationId): array {
            /** @var array<string, string> $roles */
            $roles = OrganizationRole::query()->where('organization_id', strtolower($organizationId))->whereNull('archived_at')
                ->orderBy('role_key')->pluck('parent', 'role_key')->all();

            return $roles;
        });
    }

    /**
     * Reine Regel: Manifest, freigegebener Stand, Anpassung und eigene Rollen zusammenführen.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $roles
     * @return array<string, mixed>
     */
    public static function apply(array $manifest, ?AccessConfiguration $configuration, array $roles): array
    {
        // Zugangsrolle (#161): am vollen Manifest bestimmen; der Filter unten leert auch Rollen, deren Rechte noch warten
        $accessRoles = AccessRole::names($manifest);
        $governanceOnly = AccessRole::governanceOnly($manifest);
        $released = AccessRole::released($manifest, $configuration, $roles);
        if ($accessRoles !== []) {
            $manifest[AccessRole::KEY] = $accessRoles;   // nur dann: die Bindung offener Entwürfe anderer Module bleibt gleich
        }
        $manifest[CustomRole::MANIFEST_KEY] = $roles;
        $manifest[CustomRole::CUT_KEY] = [];
        $content = [];
        if ($configuration !== null) {
            $manifest['function_roles'] = ManifestRelease::filter($manifest, $configuration->released)['function_roles'] ?? [];
            $manifest[CustomRole::CUT_KEY] = ManifestRelease::heldParents($configuration->released);
            $content = $configuration->content;
        }
        $moduleRoles = is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [];
        $mapping = [];
        foreach (RoleMapping::effective($manifest, $content) as $role => $assigned) {
            $never = self::neverSpecial($role, $roles);
            $blocked = AccessRole::isGovernance($role, $roles) ? $accessRoles : [...$accessRoles, ...$governanceOnly];
            $mapping[$role] = array_values(array_filter($assigned, fn (string $moduleRole): bool => array_key_exists($moduleRole, $moduleRoles)
                && ! in_array($moduleRole, $blocked, true)
                && ! ($never && self::special((array) $moduleRoles[$moduleRole]))));
        }
        foreach ($released as $role) {
            $mapping[$role] = [...$mapping[$role] ?? [], ...$accessRoles];
        }
        ksort($mapping);
        $manifest['function_roles'] = $mapping;

        return $manifest;
    }

    /**
     * Rollen im Übertritt gelten nur in der Registry (#37, KONZEPT-IDENT §3d UT12), auch wenn ein anderes Modul sie zuordnet.
     *
     * @param  array<string, mixed>  $access
     * @param  array<string, string>  $roles
     * @return array<string, mixed>
     */
    public static function withoutTransition(array $access, ConnectedModule $module, array $roles): array
    {
        if ($module->module_key !== Transitions::MODULE) {
            $access['function_roles'] = array_filter((array) $access['function_roles'],
                fn (string $role): bool => ! Transitions::isRole(CustomRole::base($role, $roles) ?? $role), ARRAY_FILTER_USE_KEY);
        }

        return $access;
    }

    /**
     * Darf die Rolle (oder ihre Elternrollen) Halt und eingeschränkte Bearbeitung nie erhalten (A7, E84 f)?
     *
     * @param  array<string, string>  $roles
     */
    public static function neverSpecial(string $role, array $roles): bool
    {
        return array_intersect(CustomRole::sources($role, $roles), RoleAssignments::NEVER_FOR_SPECIAL) !== [];
    }

    /** @param  array<array-key, mixed>  $abilities */
    private static function special(array $abilities): bool
    {
        foreach ($abilities as $ability) {
            if ($ability === RoleAssignments::HOLD_ABILITY || (is_string($ability) && AccessManifest::restrictsProcessing($ability))) {
                return true;
            }
        }

        return false;
    }
}
