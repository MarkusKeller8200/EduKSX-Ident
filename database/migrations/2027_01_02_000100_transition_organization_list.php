<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liste der wählbaren Schulgemeinden (#244, KONZEPT-IDENT IA17, UT17): Art der Organisation, gesetzt vom Betrieb, und Zeitpunkt
 * der Zustimmung der Schulgemeinde. Beide leer heisst: steht nicht in der Liste. Nur erweitern.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organizations', 'transition_listed_at')) {
            return;
        }
        StrictSchema::addColumns('organizations', function (Blueprint $t) {
            $t->string('kind', 30)->nullable();
            $t->timestamp('transition_listed_at')->nullable();
        });
    }

    public function down(): void
    {
        // Die leerbaren Spalten bleiben: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln.
    }
};
