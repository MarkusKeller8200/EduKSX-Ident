<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bestätigte Zuweisungen im Übertritt (#37 Teil 3; Architektur KONZEPT-IDENT §3d UT14, UT16, IA13): Einlösecodes nur als
 * Hashwert, Übergaben der Registry bis zur Bestätigung (höchstens 10 Minuten). Nur erweitern: zwei Tabellen, drei leere Spalten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transition_claims', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('transition_id')->constrained('transitions')->cascadeOnDelete();
            $t->uuid('claim_id');   // Kennung aus der Registry; bleibt nach dem Verbrauch als Einziges stehen
            $t->string('claim_hash', 64)->nullable()->unique();
            $t->string('state', 10);
            $t->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
            $t->unique(['transition_id', 'claim_id']);
            $t->index('account_id');
            $t->index('expires_at');
        });
        StrictSchema::harden('transition_claims', [
            'transition_claims_state_check' => "\"state\" in ('open', 'redeemed', 'spent')",
            'transition_claims_spent_check' => "(\"state\" = 'spent') = (\"claim_hash\" is null) and (\"state\" = 'spent') = (\"expires_at\" is null)",
            'transition_claims_account_check' => "\"state\" = 'redeemed' or \"account_id\" is null",
        ]);
        Schema::create('transition_transfers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('transition_id')->constrained('transitions')->cascadeOnDelete();
            $t->foreignUuid('instance_id')->constrained('module_instances')->cascadeOnDelete();
            $t->string('nonce', 64);
            $t->json('entries');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['transition_id', 'instance_id']);
            $t->index('instance_id');
            $t->index('expires_at');
        });
        StrictSchema::harden('transition_transfers');
        if (! Schema::hasColumn('role_assignments', 'transition_sending_id')) {
            StrictSchema::addColumns('role_assignments', function (Blueprint $t) {
                $t->uuid('transition_sending_id')->nullable();   // Kennung der abgebenden Schulgemeinde aus der Meldung; nie im Token
                $t->uuid('transition_claim_id')->nullable();
            });
        }
        if (! Schema::hasColumn('module_instances', 'return_url')) {
            StrictSchema::addColumns('module_instances', function (Blueprint $t) {
                $t->string('return_url', 300)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Die leerbaren Spalten bleiben: SQLite müsste die Tabellen neu aufbauen und verlöre STRICT und die CHECK-Regeln.
        Schema::dropIfExists('transition_transfers');
        Schema::dropIfExists('transition_claims');
    }
};
