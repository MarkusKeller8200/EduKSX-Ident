<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Lücken im Sicherheitsprotokoll schliessen, die entstehen, wenn ein Modul die Migrationen einzeln und in
 * anderer Reihenfolge übernommen hat (Core #404). Jede ergänzt nur Spalten, deren Tabelle oder Nachbarspalte schon
 * besteht; was später dazukommt, fehlt sonst dauerhaft:
 * - `security_hold_entries.clear_erasable` (2026_12_19_000100 vor 2026_12_18_000800)
 * - `security_events.target_salt` (2026_12_21_000200 vor 2026_12_18_000500)
 * - Index `security_events_target_index` (2026_12_18_000800 vor 2026_12_18_000500)
 * Bei vollständigem Stand ändert der Lauf nichts.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('security_hold_entries') && Schema::hasColumn('security_events', 'erasable_value') && ! Schema::hasColumn('security_hold_entries', 'clear_erasable')) {
            StrictSchema::addColumns('security_hold_entries', function (Blueprint $t) {
                $t->boolean('clear_erasable')->default(false);
            });
        }
        if (! Schema::hasColumn('security_events', 'hash_version')) {
            return;
        }
        if (Schema::hasColumn('security_events', 'actor_salt') && ! Schema::hasColumn('security_events', 'target_salt')) {
            StrictSchema::addColumns('security_events', function (Blueprint $t) {
                $t->string('target_salt', 64)->nullable();
            }, [
                'target_salt' => ['security_events_target_salt_check', '"target_salt" is null or "target_id" is not null'],
            ]);
        }
        if (Schema::hasColumn('security_events', 'erased_at') && ! Schema::hasIndex('security_events', 'security_events_target_index')) {
            StrictSchema::addColumns('security_events', function (Blueprint $t) {
                $t->index(['target_type', 'target_id'], 'security_events_target_index');
            });
        }
    }

    public function down(): void
    {
        // Die Spalten gehören zu früheren Migrationen und bleiben.
    }
};
