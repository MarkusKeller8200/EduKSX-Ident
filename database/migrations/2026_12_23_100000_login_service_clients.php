<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Anwendungen des Anmeldedienstes und Anfragen ohne Eintrag je Tag (#174, KONZEPT-ANMELDUNG §4b OA10). Zwei neue Tabellen. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_service_clients', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('client_id', 255)->unique();
            $t->string('label', 100);
            $t->string('purpose', 200);
            $t->string('state', 20);
            $t->foreignUuid('requested_by')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $t->string('requested_operator', 40)->nullable();
            $t->timestamp('requested_at')->nullable();
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->timestamps();
        });
        StrictSchema::harden('login_service_clients', [
            'login_service_clients_state_check' => "\"state\" in ('requested', 'active', 'removal')",
            'login_service_clients_client_check' => 'length("client_id") between 1 and 255',
        ]);
        Schema::create('unlisted_client_requests', function (Blueprint $t) {
            $t->string('client_id', 255);
            $t->date('day');
            $t->unsignedBigInteger('requests');
            $t->primary(['client_id', 'day']);
            $t->index('day');
        });
        StrictSchema::harden('unlisted_client_requests', ['unlisted_client_requests_requests_check' => '"requests" > 0']);
    }

    public function down(): void
    {
        Schema::dropIfExists('unlisted_client_requests');
        Schema::dropIfExists('login_service_clients');
    }
};
