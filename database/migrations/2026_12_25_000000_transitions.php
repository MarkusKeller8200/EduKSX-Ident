<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Übertritt (#37; Architektur KONZEPT-IDENT §3d UT2, IA11): zuletzt übernommener Stand je Übertritt, gemeldet von der
 * Registry der aufnehmenden Organisation. Nur zufällige Kennungen, kein Freitext. Nur erweitern: eine neue Tabelle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transitions', function (Blueprint $t) {
            $t->uuid('id')->primary();   // Kennung aus der Registry, nicht von Ident vergeben
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->unsignedSmallInteger('school_year');
            $t->string('state', 10);
            $t->unsignedInteger('sequence');
            $t->json('sending_organizations');
            $t->json('classes');
            $t->json('single_cases');
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index('organization_id');
        });
        StrictSchema::harden('transitions', [
            'transitions_state_check' => "\"state\" in ('open', 'closed')",
            'transitions_year_check' => '"school_year" between 2020 and 2100',
            'transitions_sequence_check' => '"sequence" >= 1',
            'transitions_closed_check' => "(\"state\" = 'closed') = (\"closed_at\" is not null)",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('transitions');
    }
};
