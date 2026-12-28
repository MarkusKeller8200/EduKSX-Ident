<?php

namespace App\Access;

use App\Models\AccessConfiguration;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\RoleCatalog;
use Illuminate\Support\Str;

/**
 * Welche Rollen eines Moduls lassen sich im Modul vergeben oder aussetzen (#183; Architektur KONZEPT-ROLLEN §8m VM3, VM4,
 * VM11, VM18, VM19)? Reine Regeln, ohne Datenbank.
 *
 * - Das Manifest nennt sie mit `assignable_roles`; ohne Freigabe der Schule wirkt das nicht.
 * - Ausgeschlossen ist jede Rolle, die mehr als fachliche Rechte einer Person gibt ({@see excluded()}). So sind auch
 *   Unvereinbarkeiten und Mindestbesetzung (VM7) nie berührt: Beide hängen an Rechten, die hier nie vorkommen.
 * - Ob ein Manifest den Schlüssel richtig verwendet, prüft der Core (`AccessManifest::problems()`, ab 0.13.0). Hier stehen
 *   dieselben Regeln für den laufenden Betrieb: Der Core gibt sie nicht heraus.
 */
final class AssignableRoles
{
    /** Schlüssel im Berechtigungsmanifest (VM18). */
    public const KEY = 'assignable_roles';

    /** Recht, im Modul zu vergeben (VM4). Es steht in der Freigabe der Schule, nie in einem Manifest und nie im Token. */
    public const RIGHT = 'access.module_roles.assign';

    /**
     * Gekennzeichnete Rollen; null, wenn das Manifest den Schlüssel nicht führt. Auch eine leere Liste ist eine Angabe:
     * Der Core des Moduls kennt dann die neuen Felder des Tokens (VM20).
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>|null
     */
    public static function marked(array $manifest): ?array
    {
        if (! is_array($manifest[self::KEY] ?? null)) {
            return null;
        }

        return array_values(array_filter($manifest[self::KEY], fn (mixed $role): bool => is_string($role) && self::excluded($manifest, $role) === null));
    }

    /** Eingeschaltet für diese Installation (VM16)? Ausgesetzte Rollen bleiben auch ohne den Schalter ausgesetzt. */
    public static function enabled(): bool
    {
        return (bool) config('ident.module_roles.enabled', false);
    }

    /** Aussetzen eingeschaltet (VM22 l)? Betrifft nur neue Aussetzungen; Laufendes gilt weiter und lässt sich aufheben. */
    public static function suspending(): bool
    {
        return self::enabled() && (bool) config('ident.module_roles.suspending', false);
    }

    /**
     * Dürfen die neuen Felder an dieses Modul (`origin`, `suspended`, `released.assignable_roles`; VM20)?
     *
     * @param  array<string, mixed>|null  $manifest
     */
    public static function shown(?array $manifest): bool
    {
        return $manifest !== null && self::enabled() && self::marked($manifest) !== null;
    }

    /**
     * Warum die Rolle nie im Modul vergeben oder ausgesetzt wird; null, wenn sie zulässig ist. Geprüft wird das ganze
     * Manifest, auch Rechte, die noch auf die Schule warten.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function excluded(array $manifest, string $role): ?string
    {
        $abilities = is_array($manifest['roles'] ?? null) ? ($manifest['roles'][$role] ?? null) : null;
        if (! is_array($abilities)) {
            return 'das Manifest kennt sie nicht';
        }
        if ($abilities === []) {
            return 'sie gibt kein Recht (Zugangsrolle oder Rolle der Governance)';
        }
        foreach ($abilities as $key) {
            $ability = is_string($key) && is_array($manifest['abilities'][$key] ?? null) ? $manifest['abilities'][$key] : null;
            $problem = match (true) {
                $ability === null => 'ein Recht ist unbekannt',
                AccessManifest::context($manifest, (string) $key) !== 'organization' => 'Recht der Plattform',
                ($ability['category'] ?? null) !== 'functional' || ($ability['protection'] ?? 'system') === 'system' => 'kein fachliches Recht',
                ! in_array('person', (array) ($ability['actors'] ?? []), true) => 'Recht nur für Dienste',
                ($ability['sensitive'] ?? true) !== false => 'besonders schützenswerte Angaben',
                ($ability[AccessManifest::ELEVATED] ?? false) !== false || str_ends_with((string) $key, AccessManifest::PROTECTED_SUFFIX) => 'geschützte Feldgruppe',
                AccessManifest::restrictsProcessing((string) $key) => 'eingeschränkte Bearbeitung',
                Str::startsWith((string) $key, ['access.', 'audit.', 'backups.', 'security.', 'security_log.']) => 'Rechteverwaltung, Protokoll oder Sicherung',
                ! in_array('organization', (array) ($ability['scope_types'] ?? []), true) => 'gilt nicht für die ganze Organisation',
                default => null,
            };
            if ($problem !== null) {
                return $problem.(is_string($key) ? " («{$key}»)" : '');
            }
        }
        // eine einzige Zuordnung genügt: auch eine Rolle, die daneben andere Funktionen erhalten (RU5; ebenso der Core)
        foreach (is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [] as $functionRole => $moduleRoles) {
            if (in_array($role, (array) $moduleRoles, true) && AccessRole::isGovernance((string) $functionRole, CustomRole::of($manifest))) {
                return 'Rolle einer Funktion der Governance';
            }
        }

        return null;
    }

    /**
     * Rechte der Rolle im freigegebenen Stand der Schule (§8k).
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    public static function rights(array $manifest, ?AccessConfiguration $published, string $role): array
    {
        $roles = $published === null ? ($manifest['roles'] ?? []) : (ManifestRelease::filter($manifest, $published->released)['roles'] ?? []);

        return array_values(array_filter((array) ($roles[$role] ?? []), is_string(...)));
    }

    /**
     * Braucht die Vergabe eine zweite Person (VM5)?
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function needsSecond(array $manifest, ?AccessConfiguration $published, string $role): bool
    {
        return array_filter(self::rights($manifest, $published, $role), fn (string $key): bool => AccessConfigurations::isProtected($manifest, $key)) !== [];
    }

    /**
     * Ist die Rolle aussetzbar (VM11 a, b)? Nie eine ausgeschlossene, nie eine mit einem Recht mit Freigabe.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function suspendable(array $manifest, ?AccessConfiguration $published, string $role): bool
    {
        return self::excluded($manifest, $role) === null
            && array_filter(self::rights($manifest, $published, $role), fn (string $key): bool => ($manifest['abilities'][$key]['approval'] ?? true) !== false) === [];
    }

    /**
     * Von der Schule freigegeben und vom Modul weiterhin gekennzeichnet (VM19). Ohne ein freigegebenes Recht gibt es
     * nichts zu vergeben.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    public static function released(array $manifest, ?AccessConfiguration $published): array
    {
        $release = $published?->assignable_release;
        if ($release === null || $release['granters'] === []) {
            return [];
        }

        return array_values(array_filter(array_intersect($release['roles'], self::marked($manifest) ?? []),
            fn (string $role): bool => self::rights($manifest, $published, $role) !== []));
    }

    /**
     * Funktionsrollen, die im Modul vergeben dürfen (VM4); nur mit vergebbaren Rollen.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    public static function granters(array $manifest, ?AccessConfiguration $published): array
    {
        return self::released($manifest, $published) === [] ? [] : ($published->assignable_release['granters'] ?? []);
    }

    /**
     * Darf die Schule das Recht zu vergeben dieser Funktionsrolle geben (VM4)? Nur Mitarbeitende und `org_admin`, nie mit
     * Leserecht auf das Sicherheitsprotokoll.
     *
     * @param  array<string, string>  $own  eigene Rollen der Organisation → Elternrolle
     */
    public static function mayGrant(string $functionRole, array $own): bool
    {
        $base = RoleCatalog::has($functionRole) ? $functionRole : CustomRole::base($functionRole, $own);

        return $base !== null && RoleCatalog::has($base) && ! str_starts_with($base, 'governance.') && ! self::readsLog($base)
            && ($base === 'org_admin' || in_array('staff', RoleCatalog::ancestors($base), true));
    }

    /** Leserecht auf das Sicherheitsprotokoll in der Vorlage der Rechteverwaltung (E88)? */
    public static function readsLog(string $functionRole): bool
    {
        return array_filter([AccessAdministration::AUDIT_READ, AccessAdministration::AUDIT_EXPORT, AccessAdministration::AUDIT_HOLD],
            fn (string $right): bool => AccessAdministration::grants($functionRole, $right)) !== [];
    }
}
