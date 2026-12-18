<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zustand von Ident (#84, eine Zeile): `state_id` (KONZEPT-BESTANDSABGLEICH BA15, wechselt nach jedem Anwenden des
 * Löschregisters), Zähler der Registereinträge, die diese Datenbank kennt, und Wächterkennung gegen unbemerktes
 * Zurückspielen (M3). Keine Personendaten. Die Zeile entsteht beim ersten Zugriff mit Zähler 0: Ein vorhandenes
 * Register wird nach dem Update darum einmal angewendet (gewollt, BETRIEB.md §10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ident_state', function (Blueprint $t) {
            $t->unsignedSmallInteger('id')->primary();
            $t->uuid('state_id');
            $t->unsignedBigInteger('register_entries')->default(0);
            $t->unsignedBigInteger('register_bytes')->default(0);
            $t->string('guard_nonce', 40)->nullable();
            $t->timestamp('register_applied_at')->nullable();
            $t->timestamps();
        });
        StrictSchema::harden('ident_state', [
            'ident_state_single_row_check' => '"id" = 1',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ident_state');
    }
};
