<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feste Organisation einer Anwendung (#162, KONZEPT-ANMELDUNG §4b OA2). Nur eine neue Tabelle (AGENTS.md, zwei Instanzen).
 * Alle Bezüge nur `set null`: Fällt Instanz, Modul oder Organisation weg, bleibt der Eintrag und sperrt die Anwendung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_bindings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('client_id', 255);
            $t->foreignUuid('instance_id')->nullable()->constrained('module_instances')->nullOnDelete();
            $t->foreignUuid('module_id')->nullable()->constrained('modules')->nullOnDelete();
            $t->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $t->uuid('bound_organization');   // Kopie der Kennung: gilt auch nach dem Löschen der Organisation
            $t->string('state', 20);
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('requested_operator', 40)->nullable();
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('order_reference', 100)->nullable();
            $t->string('operator', 40)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['client_id', 'state']);
            $t->index('instance_id');
            $t->index('module_id');
            $t->index('organization_id');
            $t->index('requested_by');
            $t->index('approved_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('client_bindings', [
            'client_bindings_state_check' => "\"state\" in ('requested', 'active', 'ended', 'rejected')",
            'client_bindings_client_check' => 'length("client_id") between 1 and 255',
        ]);
        DB::statement("create unique index client_bindings_active_unique on client_bindings (client_id) where state = 'active'");
        DB::statement("create unique index client_bindings_request_unique on client_bindings (client_id) where state = 'requested'");
    }

    public function down(): void
    {
        Schema::dropIfExists('client_bindings');
    }
};
