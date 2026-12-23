<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Zugangscode nur mit Einmalcode je Sitzung (docs/KONZEPT-ROLLEN.md E103, EduKSX-Architektur RO21 b;
 * Core #391). Nur eine neue, leere Spalte in `guest_access_codes`: `challenge_hash` markiert den Einmalcode, der erst
 * nach einem gültigen Zugangscode entsteht, und bindet ihn an die Anmeldung, in der der Zugangscode eingegeben wurde
 * (SHA-256 über 256 Bit Zufall; der Klartext liegt nur in der Serversitzung des Moduls). Nie bei einem Zugangscode;
 * das setzt `GuestAccess` durch.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-guest-access-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guest_access_codes') || Schema::hasColumn('guest_access_codes', 'challenge_hash')) {
            return;
        }
        StrictSchema::addColumns('guest_access_codes', function (Blueprint $t) {
            $t->string('challenge_hash', 64)->nullable();
        }, [
            'challenge_hash' => ['guest_access_codes_challenge_check', '"challenge_hash" is null or length("challenge_hash") = 64'],
        ]);
        // Sitzungen, die mit dem Zugangscode allein begonnen haben, enden jetzt (E103)
        if (Schema::hasTable('guest_access_sessions')) {
            $now = now()->utc()->format('Y-m-d H:i:s');
            DB::table('guest_access_sessions')->whereNull('ended_at')
                ->whereIn('guest_access_id', DB::table('guest_access_codes')->where('reusable', true)->select('guest_access_id'))
                ->update(['ended_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // Ohne die Spalte liesse sich ein Zugangscode wieder allein einlösen (E103); sie bleibt.
    }
};
