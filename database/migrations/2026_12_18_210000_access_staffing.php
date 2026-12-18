<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Besetzung als Stufe (#102, #95; KONZEPT-IDENT IA8, KONZEPT-ROLLEN EA7): Verluste einer Modulrolle mit dem Recht der
 * eingeschränkten Bearbeitung bzw. des Rechts für den Halt in den letzten 30 Tagen, **ohne Konto** (Organisation,
 * Modul, Rolle bzw. Recht, Tag), und der Beginn dieses Verlaufs in `ident_state` (Auflage C2). Nur erweitern.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_losses', function (Blueprint $t) {
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('module', 16);
            $t->string('target', 100);
            $t->date('lost_on');
            $t->primary(['organization_id', 'module', 'target', 'lost_on']);
            $t->index('lost_on');
        });
        StrictSchema::harden('access_losses', []);

        StrictSchema::addColumns('ident_state', function (Blueprint $t) {
            $t->timestamp('access_losses_since')->nullable();
        });
        DB::table('ident_state')->update(['access_losses_since' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('access_losses');
        Schema::table('ident_state', fn (Blueprint $t) => $t->dropColumn('access_losses_since'));
    }
};
