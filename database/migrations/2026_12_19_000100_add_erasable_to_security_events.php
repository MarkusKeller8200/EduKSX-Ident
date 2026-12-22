<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: leerbare Angabe im Sicherheitsprotokoll (DB-Standard A7a Regel 10, DB-E34; Core #372). Nur neue, leere
 * Spalten ausserhalb des Hashs: `erasable_value` (Wert, z. B. «pupils/<id>») und `erasable_salt` (zufälliges Salz je
 * Eintrag). In der Kette steht nur der Verweis `HMAC-SHA256(Salz, Name | Wert)` in den Angaben. Geleert werden Wert und
 * Salz zusammen; die Regel `security_events_erasable_check` lässt nur beides oder keines zu. In `security_hold_entries`
 * merkt `clear_erasable` vor, dass nach dem Ende des Halts geleert wird.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('security_events') && ! Schema::hasColumn('security_events', 'erasable_value')) {
            StrictSchema::addColumns('security_events', function (Blueprint $t) {
                $t->string('erasable_value', 255)->nullable()->index('security_events_erasable_index');
                $t->string('erasable_salt', 64)->nullable();
            }, [
                'erasable_salt' => ['security_events_erasable_check', '("erasable_value" is null) = ("erasable_salt" is null)'],
            ]);
        }
        if (Schema::hasTable('security_hold_entries') && ! Schema::hasColumn('security_hold_entries', 'clear_erasable')) {
            StrictSchema::addColumns('security_hold_entries', function (Blueprint $t) {
                $t->boolean('clear_erasable')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Die Spalten gehören zur Prüfung der Kette und bleiben.
    }
};
