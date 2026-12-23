<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal (#150, #152; KONZEPT-IDENT §3b): Schalter je Organisation mit Version des Datenschutzhinweises (VS16) und
 * Einladungen (EL1–EL13). Nur neue Tabellen und Spalten mit Vorgabe «leer»; die laufende Version arbeitet weiter.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('organizations', function (Blueprint $t) {
            $t->timestamp('portal_enabled_at')->nullable();
            $t->string('privacy_notice_url', 500)->nullable();
            $t->string('privacy_notice_version', 40)->nullable();
        });

        // seit wann ein Konto nach abgelehntem Vorschlag zu keiner Organisation gehört (VS7, I15)
        StrictSchema::addColumns('accounts', function (Blueprint $t) {
            $t->timestamp('unassigned_since')->nullable()->index();
        });

        Schema::create('invitations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $t->text('email')->nullable();
            $t->string('email_hash', 64)->nullable();
            $t->string('token_hash', 64)->nullable()->unique();
            $t->string('state', 20);
            $t->foreignUuid('invited_by')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $t->boolean('by_operator')->default(false);   // Einladung des Betriebs an die erste Person einer Schule ohne Admin-Person
            $t->foreignUuid('accepted_by')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $t->string('notice_version', 40);
            $t->string('address_match', 20)->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('decided_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            // je Adresse höchstens eine offene Einladung einer Organisation; beendete tragen keine Adresse mehr (EL9)
            $t->unique(['organization_id', 'email_hash']);
            $t->index(['state', 'expires_at']);
        });
        StrictSchema::harden('invitations', [
            'invitations_state_check' => "\"state\" in ('open', 'accepted', 'declined', 'withdrawn', 'expired')",
            'invitations_address_check' => "\"state\" = 'open' or (\"email\" is null and \"email_hash\" is null and \"token_hash\" is null)",
            'invitations_match_check' => "\"address_match\" is null or \"address_match\" in ('same', 'unverified', 'other')",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::table('accounts', function (Blueprint $t) {
            $t->dropIndex(['unassigned_since']);
            $t->dropColumn('unassigned_since');
        });
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['portal_enabled_at', 'privacy_notice_url', 'privacy_notice_version']));
    }
};
