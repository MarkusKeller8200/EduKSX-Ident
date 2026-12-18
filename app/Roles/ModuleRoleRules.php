<?php

namespace App\Roles;

use App\Models\ConnectedModule;
use EduKSX\Core\Problem\ProblemException;

/**
 * Modulrollen streng prüfen (#12): Modulschlüssel und Rolle nach den Mustern von spec/v1/oidc-claims.schema.json,
 * Modul im Modulverzeichnis angeschlossen und Rolle im Steckbrief des Moduls (#8). Nichts wird stillschweigend
 * umgeschrieben: «Glossary-Editor» ist ein Fehler, keine Rolle «glossary-editor».
 */
final class ModuleRoleRules
{
    public const MODULE_PATTERN = '/^[a-z][a-z0-9]{1,15}$/';

    public const ROLE_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /** Zeichen der CHECK-Regeln in der Datenbank (trim(...) = '' heisst: nur diese Zeichen). */
    public const MODULE_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public const ROLE_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789_';

    /**
     * @param  array<array-key, mixed>  $moduleRoles  Modulschlüssel → Rollen
     * @return array<string, list<string>> geprüft, ohne Doppel
     */
    public function validate(array $moduleRoles): array
    {
        $out = [];
        foreach ($moduleRoles as $module => $roles) {
            $module = (string) $module;
            if (preg_match(self::MODULE_PATTERN, $module) !== 1) {
                throw self::invalid("Modulschlüssel «{$module}» ungültig (Kleinbuchstaben und Ziffern, 2–16 Zeichen).");
            }
            $connected = ConnectedModule::findByKey($module);
            if ($connected === null) {
                throw self::invalid("Modul «{$module}» ist nicht im Modulverzeichnis angeschlossen.");
            }
            $allowed = $connected->roles();
            foreach ((array) $roles as $role) {
                $role = is_string($role) ? $role : '';
                if (preg_match(self::ROLE_PATTERN, $role) !== 1 || strlen($role) > 50) {
                    throw self::invalid("Rolle «{$role}» ungültig (Kleinbuchstaben, Ziffern, _; beginnt mit Buchstaben).");
                }
                if (! in_array($role, $allowed, true)) {
                    throw self::invalid("Rolle «{$role}» steht nicht im Steckbrief von «{$module}» (".(implode(', ', $allowed) ?: 'keine Rollen').').');
                }
                $out[$module][] = $role;
            }
        }

        return array_map(fn (array $r) => array_values(array_unique($r)), $out);
    }

    private static function invalid(string $detail): ProblemException
    {
        return new ProblemException(422, 'invalid_module_role', $detail);
    }
}
