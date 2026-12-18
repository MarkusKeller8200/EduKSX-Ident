<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ausgangswarteschlange der S4-Ereignisse (#9, Plattform S4, SP6): das Ereignis als fertiger CloudEvents-Text (nur IDs,
 * geprüft gegen event.schema.json) und je abonnierendem Modul eine Zustellung mit Versuchen und nächstem Termin.
 * Geschrieben in derselben Transaktion wie die Änderung; aufbewahrt nur begrenzt (ident.events.retention_days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type', 80);
            $t->string('subject', 255)->nullable();
            $t->text('payload');
            $t->timestamps();
            $t->index('created_at');
        });
        StrictSchema::harden('outbox_events', [
            'outbox_events_type_check' => 'length("type") between 5 and 80',
        ]);

        Schema::create('event_deliveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('event_id')->constrained('outbox_events')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->string('status', 12);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->unsignedSmallInteger('last_status')->nullable();
            $t->string('last_error', 40)->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->unique(['event_id', 'module_id']);
            $t->index('module_id');
            $t->index(['status', 'next_attempt_at']);
        });
        StrictSchema::harden('event_deliveries', [
            'event_deliveries_status_check' => "\"status\" in ('pending', 'delivered', 'failed')",
            'event_deliveries_attempts_check' => '"attempts" >= 0',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('event_deliveries');
        Schema::dropIfExists('outbox_events');
    }
};
