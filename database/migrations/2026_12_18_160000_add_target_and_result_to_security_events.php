<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Ziel und Ergebnis im Sicherheitsprotokoll (#188, K1, K2). Nur neue, leere Spalten: Bestehende Einträge
 * und ihre Kette bleiben unverändert gültig. `target_ref` ist wie `actor_ref` ein Pseudonym des Ziels und geht in
 * den Hash ein; `target_id` darf bei einer Kontolöschung entfernt werden. `hash_version` nennt die Feldliste des
 * Hashs (leer = bisherige Liste, 2 = mit Ziel und Ergebnis).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('security_events') || Schema::hasColumn('security_events', 'hash_version')) {
            return;
        }
        StrictSchema::addColumns('security_events', function (Blueprint $t) {
            $t->string('target_type', 40)->nullable();
            $t->string('target_id', 255)->nullable();
            $t->string('target_ref', 64)->nullable();
            $t->string('result', 10)->nullable();
            $t->integer('hash_version')->nullable();
        }, [
            'result' => ['security_events_result_check', "\"result\" is null or \"result\" in ('ok', 'denied', 'failed')"],
        ]);
    }

    public function down(): void
    {
        // Die Spalten gehören zur Kette neuer Einträge und bleiben.
    }
};
