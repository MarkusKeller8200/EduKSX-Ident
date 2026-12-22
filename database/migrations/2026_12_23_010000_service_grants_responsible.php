<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zweck und verantwortliche Person je Dienst (#132, KONZEPT-ROLLEN §8i DT8, §8h MX15). Nur neue, leere Spalten
 * (AGENTS.md, zwei Instanzen); bestehende Einträge ohne verantwortliche Person meldet der tägliche Lauf.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('service_grants', function (Blueprint $t) {
            $t->string('purpose', 200)->nullable();
            $t->uuid('responsible_id')->nullable();
            $t->timestamp('responsible_lost_at')->nullable();
            $t->index('responsible_id');
        }, references: ['responsible_id' => ['accounts', 'set null']]);
    }

    public function down(): void
    {
        Schema::table('service_grants', function (Blueprint $t) {
            $t->dropConstrainedForeignId('responsible_id');
            $t->dropColumn(['purpose', 'responsible_lost_at']);
        });
    }
};
