<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Letzte Entsperrung einer Zuweisung (#168, Architektur KONZEPT-ROLLEN §8h MX22): Danach gilt sie nicht mehr
 * ununterbrochen, die Wartefrist der zweiten Person beginnt neu. Nur neue, leere Spalten (zwei Instanzen, AGENTS.md).
 */
return new class extends Migration
{
    private const TABLES = ['role_assignments', 'platform_assignments'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            StrictSchema::addColumns($table, function (Blueprint $t) {
                $t->timestamp('resumed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('resumed_at');
            });
        }
    }
};
