<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: nicht rückführbare Referenz nach der Kontolöschung (docs/KONZEPT-ROLLEN.md E104, F104; EduKSX-Architektur
 * RO22 a, DB-Standard A7a Regeln 2 und 10; Core #397). Nur neue, leere Spalten ausserhalb des Hashs: `actor_salt` und
 * `target_salt`, zufällig je Eintrag. `actor_ref` und `target_ref` sind ab dann `HMAC-SHA256(Salz, event_id | Kennung)`;
 * beim Vergessen eines Kontos wird das Salz mit der Kennung geleert, danach lässt sich die Referenz aus Kennung,
 * E-Mail-Adresse oder `subject` nicht mehr nachrechnen. Ein Salz steht nur neben seiner Kennung.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('security_events') || Schema::hasColumn('security_events', 'actor_salt')) {
            return;
        }
        $target = Schema::hasColumn('security_events', 'target_id');
        StrictSchema::addColumns('security_events', function (Blueprint $t) use ($target) {
            $t->string('actor_salt', 64)->nullable();
            if ($target) {
                $t->string('target_salt', 64)->nullable();
            }
        }, [
            'actor_salt' => ['security_events_actor_salt_check', '"actor_salt" is null or "actor_id" is not null'],
            ...($target ? ['target_salt' => ['security_events_target_salt_check', '"target_salt" is null or "target_id" is not null']] : []),
        ]);
    }

    public function down(): void
    {
        // Die Spalten gehören zur Prüfung der Kette und bleiben.
    }
};
