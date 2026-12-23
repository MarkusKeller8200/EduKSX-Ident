<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freigabe der Zugangsrolle je Schule und Modul (#161, Architektur KONZEPT-ROLLEN §8j GR3): Modulrolle,
 * Funktionsrollen, Aufgabe der Schule und Auftrag. Nur eine neue, leere Spalte (zwei Instanzen, AGENTS.md); leer heisst
 * nicht freigegeben.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('access_configurations', function (Blueprint $t) {
            $t->json('access_release')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('access_configurations', function (Blueprint $t) {
            $t->dropColumn('access_release');
        });
    }
};
