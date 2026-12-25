<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abgebende Schule einer Zuweisung im Übertritt, wenn Ident sie führt (#37, KONZEPT-IDENT §3d UT12): Endet dort die
 * Zugehörigkeit der Person, endet die Zuweisung. Leer heisst: Ident führt die abgebende Schule nicht. Mit der Schule
 * wird auch die Zuweisung gelöscht (cascade): Ein leerer Wert liesse sie sonst ohne ihre Voraussetzung weiterlaufen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('role_assignments', 'sending_organization_id')) {
            return;
        }
        StrictSchema::addColumns('role_assignments', function (Blueprint $t) {
            $t->uuid('sending_organization_id')->nullable();
            $t->index('sending_organization_id');
        }, references: ['sending_organization_id' => ['organizations', 'cascade']]);
    }

    public function down(): void
    {
        // Die leerbare Spalte bleibt: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln.
    }
};
