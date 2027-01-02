<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Austritte (#260, KONZEPT-IDENT ZK9, SL4): Ende einer befristeten Zugehörigkeit, Merkmal «Adresse vom Anbieter bestätigt» und
 * Entzüge aus einem Listenabgleich. Nur erweitern; bestehende Zugehörigkeiten befristet der nächste Lauf.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('memberships', 'valid_until')) {
            StrictSchema::addColumns('memberships', function (Blueprint $t) {
                $t->timestamp('valid_until')->nullable();
            });
        }
        if (! Schema::hasColumn('memberships', 'kept_at')) {
            StrictSchema::addColumns('memberships', function (Blueprint $t) {
                $t->timestamp('kept_at')->nullable();   // nach dem Ablauf geblieben, weil sonst niemand die Schule verwaltet (E48)
            });
        }
        if (! Schema::hasColumn('accounts', 'email_confirmed_at')) {
            StrictSchema::addColumns('accounts', function (Blueprint $t) {
                $t->timestamp('email_confirmed_at')->nullable();
            });
        }
        if (! Schema::hasTable('membership_removals')) {
            Schema::create('membership_removals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
                $t->string('state', 20);
                $t->text('membership_ids');   // JSON; leer, sobald entschieden ist
                $t->unsignedInteger('people');
                $t->foreignUuid('requested_by')->nullable()->index()->constrained('accounts')->nullOnDelete();
                $t->foreignUuid('decided_by')->nullable()->index()->constrained('accounts')->nullOnDelete();
                $t->timestamp('decided_at')->nullable();
                $t->unsignedInteger('lock_version')->default(0);
                $t->timestamps();
                $t->index(['organization_id', 'state']);
            });
            StrictSchema::harden('membership_removals', ['membership_removals_state_check' => "\"state\" in ('requested', 'done', 'rejected', 'expired')"]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_removals');
        // Die leerbaren Spalten bleiben: SQLite müsste die Tabellen neu aufbauen und verlöre STRICT und die CHECK-Regeln.
    }
};
