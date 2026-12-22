<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Erster Organisations-Admin (#36 T8; Rollenkonzept E25, E48, E54): Antrag des Plattformbetriebs, den die von der Schule
 * benannte Stelle über Link und Einmalcode bestätigt. Keine Namen und keine Adressen; die Stelle nur als Funktion.
 * Link und Code liegen als Hash in den Tabellen des Core (`guest_accesses`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('first_admin_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('confirming_function', 100);
            $t->uuid('guest_access_id')->nullable();
            $t->string('state', 20);
            $t->timestamp('expires_at');
            $t->timestamp('decided_at')->nullable();
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['organization_id', 'state']);
            $t->index('account_id');
            $t->index('guest_access_id');
            $t->index('decided_at');
        });
        StrictSchema::harden('first_admin_requests', [
            'first_admin_requests_state_check' => "\"state\" in ('open', 'confirmed', 'rejected', 'withdrawn', 'expired')",
            'first_admin_requests_function_check' => 'length("confirming_function") between 1 and 100',
            'first_admin_requests_order_check' => 'length("order_reference") between 1 and 100',
        ]);
        // höchstens ein offener Antrag je Organisation (zwei Instanzen)
        Schema::getConnection()->statement("create unique index first_admin_requests_open_unique on first_admin_requests (organization_id) where state = 'open'");
    }

    public function down(): void
    {
        Schema::dropIfExists('first_admin_requests');
    }
};
