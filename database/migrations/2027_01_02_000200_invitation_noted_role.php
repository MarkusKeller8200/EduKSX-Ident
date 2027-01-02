<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Vorgemerkte Funktionsrolle einer einzelnen Einladung (#257, KONZEPT-IDENT EL2); leer = keine. Nur erweitern. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('invitations', 'noted_role')) {
            return;
        }
        StrictSchema::addColumns('invitations', function (Blueprint $t) {
            $t->string('noted_role', 120)->nullable();
        });
    }

    public function down(): void
    {
        // Die leerbare Spalte bleibt: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln.
    }
};
