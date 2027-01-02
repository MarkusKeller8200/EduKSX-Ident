<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zuweisung im Übertritt ohne Bindung an eine abgebende Schule in Ident (#244, KONZEPT-IDENT §3d UT17): Zeitpunkt der letzten
 * Bestätigung, ab dem die 90 Tage laufen. Leer heisst: gebunden oder keine Rolle im Übertritt. Nur erweitern.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('role_assignments', 'unbound_confirmed_at')) {
            return;
        }
        StrictSchema::addColumns('role_assignments', function (Blueprint $t) {
            $t->timestamp('unbound_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        // Die leerbare Spalte bleibt: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln.
    }
};
