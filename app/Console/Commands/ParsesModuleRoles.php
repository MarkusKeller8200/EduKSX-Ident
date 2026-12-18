<?php

namespace App\Console\Commands;

/** Rollen in der Form `modul:rolle` aus einer Befehlsoption lesen (ident:confirm, ident:roles). */
trait ParsesModuleRoles
{
    /**
     * @param  array<array-key, mixed>  $specs
     * @return array<string, list<string>>|null null bei falscher Form (Meldung ist ausgegeben)
     */
    private function parseModuleRoles(array $specs): ?array
    {
        $roles = [];
        foreach ($specs as $spec) {
            [$module, $role] = array_pad(explode(':', (string) $spec, 2), 2, '');
            if ($module === '' || $role === '') {
                $this->error("Rolle «{$spec}» muss die Form modul:rolle haben.");

                return null;
            }
            $roles[$module][] = $role;
        }

        return $roles;
    }
}
