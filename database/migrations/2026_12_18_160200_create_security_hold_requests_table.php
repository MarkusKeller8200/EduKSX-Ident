<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Anträge auf einen Halt im Sicherheitsprotokoll (docs/KONZEPT-ROLLEN.md E76, F78 a; #188). Setzen,
 * Verlängern und Aufheben eines Halts wirken erst, wenn eine zweite Person den Antrag bestätigt hat. Die Angaben des
 * Antrags (Geschäftsnummer, Auswahl) stehen nur, solange er offen ist; mit dem Entscheid werden sie entfernt.
 * Hilfstabelle ohne Fachdaten. Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('security_hold_requests')) {
            return;
        }
        Schema::create('security_hold_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('security_hold_id')->nullable()->index('security_hold_requests_hold_index');
            $t->string('step', 10);
            $t->string('state', 10);
            $t->json('payload')->nullable();
            $t->string('requested_by_id', 255)->nullable();
            $t->string('decided_by_id', 255)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'state'], 'security_hold_requests_state_index');
        });
        StrictSchema::harden('security_hold_requests', [
            'security_hold_requests_step_check' => "\"step\" in ('place', 'extend', 'release')",
            'security_hold_requests_state_check' => "\"state\" in ('open', 'confirmed', 'rejected')",
            'security_hold_requests_decided_check' => '("state" = \'open\') = ("decided_at" is null)',
            'security_hold_requests_payload_check' => '"state" = \'open\' or "payload" is null',
        ]);
        // je Halt höchstens ein offener Antrag, auch bei gleichzeitigen Anfragen
        DB::statement('create unique index "security_hold_requests_open_unique" on "security_hold_requests" ("security_hold_id") where "state" = \'open\'');
        StrictSchema::comment('security_hold_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('security_hold_requests');
    }
};
