<?php

namespace App\Access;

use App\Models\AccessConfiguration;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\RoleCatalog;

/**
 * Zugangsrolle eines Moduls (#161; Architektur KONZEPT-ROLLEN §8j, RO27, GR1 bis GR4, GR7) als reine Regeln: die eine
 * Modulrolle ohne ein einziges Recht, die im Modul nur das Konto bei der ersten Anmeldung begründet.
 *
 * - Höchstens eine je Modul; erkannt am Manifest, weil sie dort keine Rechte hat (GR1). Keine Zugangsrolle ist eine Rolle
 *   ohne Rechte, die das Modul nur für Funktionen der Governance vorsieht: Sie bringt die Funktion ins Token, damit der
 *   Core das Recht auf den Halt gibt (z. B. `audit_hold` der Registry).
 * - Nur aus Funktionsrollen der Mitarbeitenden (Gruppe `staff` des Katalogs und davon abgeleitete eigene Rollen), nie
 *   für Lernende, Erziehungsberechtigte, Behörden, Externe oder `org_admin` allein (GR2).
 * - Der Vorschlag des Moduls wirkt nie von selbst, auch nicht als Ausgangsstand einer neuen Schule: Es gilt nur, was die
 *   Schule je Funktionsrolle freigegeben hat und das Modul weiterhin vorschlägt (GR3).
 * - Sie wird nie vererbt: Jede Funktionsrolle ist einzeln freigegeben oder abgewählt.
 */
final class AccessRole
{
    /** Schlüssel im Manifest der Organisation: Namen der Modulrollen ohne Rechte. */
    public const KEY = 'access_roles';

    /** Bereiche, deren Personen in derselben Organisation nie eine Zugangsrolle erhalten (GR2, GR7). */
    public const EXCLUDED_AREAS = ['pupil', 'parent'];

    /**
     * Modulrollen ohne ein einziges Recht, ausser denen allein für die Governance.
     *
     * @param  array<array-key, mixed>  $manifest  Manifest des Moduls, vor dem Filter auf den freigegebenen Stand
     * @return list<string>
     */
    public static function names(array $manifest): array
    {
        $names = [];
        foreach (self::table($manifest, 'roles') as $role => $abilities) {
            $for = array_keys(array_filter(self::table($manifest, 'function_roles'), fn (mixed $given): bool => in_array((string) $role, (array) $given, true)));
            $governance = $for !== [] && array_filter($for, fn (int|string $functionRole): bool => ! str_starts_with((string) $functionRole, 'governance.')) === [];
            if ($abilities === [] && ! $governance) {
                $names[] = (string) $role;
            }
        }

        return $names;
    }

    /**
     * Modulrollen ohne Rechte, die das Modul allein für die Governance vorsieht. Auch eine Schule darf sie nur dort zuordnen,
     * sonst käme eine Person ohne Freigabe nach GR3 zu einem Eintrag im Token.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function governanceOnly(array $manifest): array
    {
        $empty = array_map(strval(...), array_keys(array_filter(self::table($manifest, 'roles'), fn (mixed $abilities): bool => $abilities === [])));

        return array_values(array_diff($empty, self::names($manifest)));
    }

    /**
     * Ist die Funktionsrolle oder eine ihrer Elternrollen eine Funktion der Governance?
     *
     * @param  array<string, string>  $roles  eigene Rollen der Schule
     */
    public static function isGovernance(string $functionRole, array $roles): bool
    {
        return array_filter(CustomRole::sources($functionRole, $roles), fn (string $source): bool => str_starts_with($source, 'governance.')) !== [];
    }

    /** @param  array<array-key, mixed>  $manifest */
    public static function name(array $manifest): ?string
    {
        $names = self::names($manifest);

        return count($names) === 1 ? $names[0] : null;
    }

    /**
     * Verstösse eines neuen Manifests gegen GR1 und GR2.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function problems(array $manifest): array
    {
        $names = self::names($manifest);
        $problems = count($names) > 1 ? ['access.roles: Höchstens eine Modulrolle ohne Rechte (Zugangsrolle, GR1): '.implode(', ', $names).'.'] : [];
        foreach (self::table($manifest, 'function_roles') as $functionRole => $moduleRoles) {
            if (array_intersect($names, (array) $moduleRoles) !== [] && ! self::eligible((string) $functionRole, [])) {
                $problems[] = "function_roles «{$functionRole}»: Die Zugangsrolle ist nur für Mitarbeitende zulässig (GR2).";
            }
        }

        return $problems;
    }

    /**
     * Gehört die Funktionsrolle zu den Mitarbeitenden (GR2)?
     *
     * @param  array<string, string>  $own  eigene Rollen der Organisation → Elternrolle
     */
    public static function eligible(string $functionRole, array $own): bool
    {
        $base = RoleCatalog::has($functionRole) ? $functionRole : CustomRole::base($functionRole, $own);

        return $base !== null && RoleCatalog::has($base) && in_array('staff', RoleCatalog::ancestors($base), true);
    }

    /**
     * Funktionsrollen, für die das Modul die Zugangsrolle vorschlägt.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function proposed(array $manifest): array
    {
        $name = self::name($manifest);
        $proposed = [];
        foreach ($name === null ? [] : self::table($manifest, 'function_roles') as $functionRole => $moduleRoles) {
            if (in_array($name, (array) $moduleRoles, true) && self::eligible((string) $functionRole, [])) {
                $proposed[] = (string) $functionRole;
            }
        }
        sort($proposed);

        return $proposed;
    }

    /**
     * Darf die Schule die Zugangsrolle für diese Funktionsrolle freigeben? Vorgeschlagen ist sie selbst oder, bei einer
     * eigenen Rolle der Schule, die Rolle des Katalogs, von der sie abgeleitet ist.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<string, string>  $own
     */
    public static function releasable(array $manifest, string $functionRole, array $own): bool
    {
        $base = RoleCatalog::has($functionRole) ? $functionRole : CustomRole::base($functionRole, $own);

        return $base !== null && in_array($base, self::proposed($manifest), true);
    }

    /**
     * Funktionsrollen, für die die Zugangsrolle in der Organisation gilt.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<string, string>  $own
     * @return list<string>
     */
    public static function released(array $manifest, ?AccessConfiguration $configuration, array $own): array
    {
        $release = $configuration?->access_release;
        if ($release === null || $release['role'] !== self::name($manifest)) {
            return [];
        }

        return array_values(array_filter($release['for'], fn (string $role): bool => self::releasable($manifest, $role, $own)));
    }

    /**
     * Freigegebener Stand des Manifests ({@see ManifestRelease::snapshot()}) ohne die Zugangsrolle: Erhält sie später ein
     * Recht, ist sie eine gewöhnliche Modulrolle und wartet als neue auf die Schule (E74).
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, array<string, string>>
     */
    public static function snapshot(array $manifest): array
    {
        $names = self::names($manifest);
        $snapshot = ManifestRelease::snapshot($manifest);
        $snapshot[ManifestRelease::TEMPLATE] = array_filter($snapshot[ManifestRelease::TEMPLATE] ?? [],
            fn (string $item): bool => ! in_array(substr($item, (int) strrpos($item, '/') + 1), $names, true), ARRAY_FILTER_USE_KEY);

        return $snapshot;
    }

    /**
     * Wartende Änderungen eines Updates ohne die Zugangsrolle: Sie wartet nicht auf die Übernahme des Updates, sondern
     * auf ihre eigene Freigabe.
     *
     * @param  array<string, list<string>>  $updates
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, list<string>>
     */
    public static function withoutProposal(array $updates, array $manifest): array
    {
        $names = self::names($manifest);
        $template = array_values(array_filter($updates[ManifestRelease::TEMPLATE] ?? [],
            fn (string $item): bool => ! in_array(substr($item, (int) strrpos($item, '/') + 1), $names, true)));
        unset($updates[ManifestRelease::TEMPLATE]);

        return $template === [] ? $updates : [ManifestRelease::TEMPLATE => $template, ...$updates];
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return array<array-key, mixed>
     */
    private static function table(array $manifest, string $part): array
    {
        return is_array($manifest[$part] ?? null) ? $manifest[$part] : [];
    }
}
