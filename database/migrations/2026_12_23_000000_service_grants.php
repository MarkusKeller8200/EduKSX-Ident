<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rechte der Dienste für Zugriffstoken aus Client Credentials (#132, KONZEPT-PLATTFORM S2): ein Dienstkonto von Zitadel
 * hat höchstens einen laufenden Eintrag und damit genau ein Zielmodul. Nur eine neue Tabelle (AGENTS.md, zwei Instanzen).
 * Kein Geheimnis; Personenbezug nur über handelnde Konten (nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 60);
            $t->string('issuer', 255);
            $t->string('subject', 255);
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->foreignUuid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $t->json('scopes');
            $t->string('state', 20);
            $t->timestamp('valid_until');
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('requested_operator', 40);
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('release_reference', 100)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->date('last_issued_on')->nullable();
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['module_id', 'state']);
            $t->index('organization_id');
            $t->index('requested_by');
            $t->index('approved_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('service_grants', [
            'service_grants_state_check' => "\"state\" in ('requested', 'active', 'suspended', 'revoked', 'rejected')",
            'service_grants_subject_check' => 'length("subject") between 1 and 255',
            'service_grants_order_check' => 'length("order_reference") between 1 and 100',
        ]);
        DB::statement("create unique index service_grants_live_unique on service_grants (issuer, subject) where state in ('active', 'suspended')");
        DB::statement("create unique index service_grants_request_unique on service_grants (issuer, subject) where state = 'requested'");
    }

    public function down(): void
    {
        Schema::dropIfExists('service_grants');
    }
};
