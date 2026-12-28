<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lokal geführte Rollen als Vorschläge (#159; Architektur KONZEPT-ROLLEN §8n, KONZEPT-IDENT IA12): Freigabe je Schule und
 * Modul, Übergaben bis zur Bestätigung (höchstens 10 Minuten), Vorschläge und danach nur ein Merker. Nur neue Tabellen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_proposal_openings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->string('order_reference', 100);
            $t->string('operator', 60);
            $t->timestamps();
            $t->unique(['organization_id', 'module_id']);
            $t->index('module_id');
        });
        StrictSchema::harden('access_proposal_openings');
        Schema::create('access_proposal_transfers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('instance_id')->constrained('module_instances')->cascadeOnDelete();
            $t->string('nonce', 64);
            $t->json('entries');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['instance_id', 'organization_id']);
            $t->index('organization_id');
            $t->index('expires_at');
        });
        StrictSchema::harden('access_proposal_transfers');
        Schema::create('access_proposals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('role', 50);   // bisherige Rolle im Modul, ungeprüfte Angabe
            $t->string('state', 10);
            $t->string('valid_until', 10)->nullable();   // letzter Tag, Obergrenze; nur solange offen
            $t->unsignedSmallInteger('lapses')->default(0);
            $t->timestamp('expires_at');   // offen: Verfall; sonst: Löschung des Merkers
            $t->timestamps();
            $t->unique(['organization_id', 'module_id', 'account_id', 'role']);
            $t->index('module_id');
            $t->index('account_id');
            $t->index('expires_at');
        });
        StrictSchema::harden('access_proposals', [
            'access_proposals_state_check' => "\"state\" in ('open', 'confirmed', 'rejected', 'lapsed')",
            'access_proposals_until_check' => "\"state\" = 'open' or \"valid_until\" is null",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('access_proposals');
        Schema::dropIfExists('access_proposal_transfers');
        Schema::dropIfExists('access_proposal_openings');
    }
};
