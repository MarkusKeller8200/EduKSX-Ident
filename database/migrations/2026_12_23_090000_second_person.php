<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zweite Person bei neuen Rechten einer Plattformrolle (#173, KONZEPT-ROLLEN §8k FS9) und beim Vermerk für die
 * E-Mail-Adresse beim Verknüpfen (#170, KONZEPT-ANMELDUNG FA8). Neue Spalten; allein gesetzte Vermerke für die
 * E-Mail-Adresse fallen weg.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('module_access_manifests', function (Blueprint $t) {
            $t->uuid('requested_by')->nullable();
            $t->string('requested_operator', 40)->nullable();
            $t->timestamp('requested_at')->nullable();
            $t->string('requested_against', 64)->nullable();
            $t->index('requested_by');
        }, [], ['requested_by' => ['accounts', 'set null']]);
        StrictSchema::addColumns('client_permits', function (Blueprint $t) {
            $t->string('state', 20)->default('active');
            $t->uuid('requested_by')->nullable();
            $t->string('requested_operator', 40)->nullable();
            $t->boolean('school_consent')->default(false);
            $t->index('requested_by');
        }, ['state' => ['client_permits_state_check', "\"state\" in ('requested', 'active')"]], ['requested_by' => ['accounts', 'set null']]);
        // bis 0.4.0-beta.6 von einer Person allein gesetzt: neu beantragen
        DB::table('client_permits')->where('kind', 'link_email')->delete();
    }

    public function down(): void
    {
        Schema::table('client_permits', function (Blueprint $t) {
            $t->dropConstrainedForeignId('requested_by');
            $t->dropColumn(['state', 'requested_operator', 'school_consent']);
        });
        Schema::table('module_access_manifests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('requested_by');
            $t->dropColumn(['requested_operator', 'requested_at', 'requested_against']);
        });
    }
};
