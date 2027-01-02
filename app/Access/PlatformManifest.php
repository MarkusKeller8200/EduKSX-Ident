<?php

namespace App\Access;

use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\PlatformAudit;

/**
 * Plattformrollen eines freigegebenen Manifests (R45, E87), nach denselben Regeln wie im lokalen Betrieb des Core
 * (`Access\PlatformAssignments`), dort aber fest an die Einstellungen des eigenen Moduls gebunden.
 */
final class PlatformManifest
{
    /**
     * Modulrollen, deren Rechte alle im Kontext der Plattform liegen; gemischte oder unklare Rollen nie.
     *
     * @param  array<string, mixed>  $access
     * @return list<string>
     */
    public static function roles(array $access): array
    {
        $out = [];
        foreach (is_array($access['roles'] ?? null) ? $access['roles'] : [] as $role => $abilities) {
            if (! is_string($role) || $role === PlatformAudit::ROLE || ! is_array($abilities) || $abilities === []) {
                continue;
            }
            $platform = array_filter($abilities, fn ($ability): bool => is_string($ability) && AccessManifest::context($access, $ability) === 'platform');
            if (count($platform) === count($abilities)) {
                $out[] = $role;
            }
        }

        return $out;
    }

    /**
     * Fachliche Plattformrollen für die leichte Stufe (E87).
     *
     * @param  array<string, mixed>  $access
     * @return list<string>
     */
    public static function lightRoles(array $access): array
    {
        return AccessManifest::problems($access) === []
            ? array_values(array_intersect(AccessManifest::functionalPlatformRoles($access), self::roles($access))) : [];
    }

    /**
     * Betriebsrolle des Moduls (PP5), wie im Core: eine Plattformrolle, nie eine fachliche; null, wenn das Manifest keine nennt.
     *
     * @param  array<string, mixed>  $access
     */
    public static function operatorRole(array $access): ?string
    {
        $role = $access[AccessManifest::OPERATOR_ROLE] ?? null;

        return is_string($role) && in_array($role, self::roles($access), true) && ! in_array($role, self::lightRoles($access), true) ? $role : null;
    }

    /**
     * Hat die Rolle ein Recht der Kategorie (`access` = Rechteverwaltung, `governance` = Kontrolle)?
     *
     * @param  array<string, mixed>  $access
     */
    public static function hasCategory(array $access, string $role, string $category): bool
    {
        $abilities = is_array($access['abilities'] ?? null) ? $access['abilities'] : [];
        foreach ((array) ($access['roles'][$role] ?? []) as $ability) {
            if (is_string($ability) && is_array($abilities[$ability] ?? null) && ($abilities[$ability]['category'] ?? null) === $category) {
                return true;
            }
        }

        return false;
    }
}
