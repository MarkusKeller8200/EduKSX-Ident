<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: offene Anträge für heikle Befehle auf dem Server (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8o SB3; #555). Eine
 * Zeile besteht nur, solange der Antrag offen ist, höchstens 7 Tage; der Nachweis steht im Sicherheitsprotokoll. Hilfstabelle ohne
 * Fachdaten. Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('command_requests')) {
            return;
        }
        Schema::create('command_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('command', 60);
            $t->string('step', 40);
            $t->uuid('organization_id')->nullable();
            $t->string('account', 255)->nullable();
            $t->string('reference', 50);
            $t->string('requested_by', 8);
            $t->string('request_key', 64)->unique('command_requests_key_unique');
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->index('command_requests_expires_index');
        });
        StrictSchema::harden('command_requests', [
            'command_requests_expires_check' => '"expires_at" > "created_at"',
        ]);
        StrictSchema::comment('command_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('command_requests');
    }
};
