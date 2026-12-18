<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modulrollen streng (#12): CHECK-Regeln nach den Mustern von spec/v1/oidc-claims.schema.json (Modulschlüssel
 * ^[a-z][a-z0-9]{1,15}$, Rolle ^[a-z][a-z0-9_]*$). Nur mit Funktionen, die SQLite und PostgreSQL kennen (length,
 * substr, trim). SQLite kann Regeln nicht ändern: Tabelle neu aufbauen und Zeilen übernehmen. Verletzt eine
 * bestehende Zeile die neuen Regeln, bricht die Migration ab und ändert nichts.
 */
return new class extends Migration
{
    private const STRICT = [
        'module_roles_module_check' => 'length("module") between 2 and 16'
            .' and trim(substr("module", 1, 1), \'abcdefghijklmnopqrstuvwxyz\') = \'\''
            .' and trim("module", \'abcdefghijklmnopqrstuvwxyz0123456789\') = \'\'',
        'module_roles_role_check' => 'length("role") between 1 and 50'
            .' and trim(substr("role", 1, 1), \'abcdefghijklmnopqrstuvwxyz\') = \'\''
            .' and trim("role", \'abcdefghijklmnopqrstuvwxyz0123456789_\') = \'\'',
    ];

    private const LOOSE = [
        'module_roles_module_check' => 'length("module") between 2 and 20 and "module" = lower("module")',
        'module_roles_role_check' => 'length("role") between 1 and 50 and "role" = lower("role")',
    ];

    public function up(): void
    {
        $rows = DB::table('module_roles')->get()->map(fn ($r) => (array) $r)->all();
        $invalid = array_filter($rows, fn (array $r) => preg_match('/^[a-z][a-z0-9]{1,15}$/', (string) $r['module']) !== 1
            || preg_match('/^[a-z][a-z0-9_]*$/', (string) $r['role']) !== 1);
        if ($invalid !== []) {
            throw new RuntimeException(count($invalid).' Modulrollen verletzen die neuen Regeln (#12); zuerst bereinigen.');
        }
        $this->rebuild($rows, self::STRICT);
    }

    public function down(): void
    {
        $this->rebuild(DB::table('module_roles')->get()->map(fn ($r) => (array) $r)->all(), self::LOOSE);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $checks
     */
    private function rebuild(array $rows, array $checks): void
    {
        Schema::drop('module_roles');
        Schema::create('module_roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('membership_id')->constrained()->cascadeOnDelete();
            $t->string('module', 20);
            $t->string('role', 50);
            $t->timestamps();
            $t->unique(['membership_id', 'module', 'role']);
        });
        StrictSchema::harden('module_roles', $checks);
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('module_roles')->insert($chunk);
        }
    }
};
