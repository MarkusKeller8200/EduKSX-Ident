<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Protokoll gelöschter Organisationen (#437, KONZEPT-ROLLEN §8g AI8): schriftliche Weisung vor der Löschung und der
 * Zeitpunkt, ab dem niemand die Einträge mehr liest. Nur Organisation und Geschäftsnummer, keine Konten.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_closed_organizations', function (Blueprint $t) {
            $t->uuid('organization_id')->primary();
            $t->string('instruction', 10)->nullable();
            $t->string('case_ref', 50)->nullable();
            $t->timestamp('instructed_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('settled_at')->nullable();
        });
        StrictSchema::harden('security_closed_organizations', [
            'security_closed_organizations_instruction_check' => '"instruction" in (\'handover\', \'delete\')',
            'security_closed_organizations_case_check' => '("instruction" is null) = ("case_ref" is null) and ("instruction" is null) = ("instructed_at" is null)',
            'security_closed_organizations_use_check' => '"instruction" is not null or "closed_at" is not null',
            'security_closed_organizations_settled_check' => '"settled_at" is null or "instruction" is not null',
        ]);
        StrictSchema::comment('security_closed_organizations');
    }

    public function down(): void
    {
        Schema::dropIfExists('security_closed_organizations');
    }
};
