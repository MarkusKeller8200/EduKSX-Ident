<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Übernommener Vorschlag (#159, UE6, UE9): die Zuweisung daraus, damit ein offener oder abgelehnter Antrag nicht als übernommen gilt. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('access_proposals', 'assignment_id')) {   // bleibt beim Zurückrollen bestehen
            StrictSchema::addColumns('access_proposals', function (Blueprint $t) {
                $t->uuid('assignment_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        // die leere Spalte bleibt: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln
    }
};
