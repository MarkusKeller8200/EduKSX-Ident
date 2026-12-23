<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Vermerke des Betriebs je Anwendung (#170, KONZEPT-ANMELDUNG §4b OA4, §4 FA8, §4a VK13). Nur eine neue Tabelle. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_permits', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('client_id', 255);
            $t->string('kind', 20);
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->timestamps();
            $t->unique(['client_id', 'kind']);
        });
        StrictSchema::harden('client_permits', [
            'client_permits_kind_check' => "\"kind\" in ('login_only', 'link_email')",
            'client_permits_client_check' => 'length("client_id") between 1 and 255',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('client_permits');
    }
};
