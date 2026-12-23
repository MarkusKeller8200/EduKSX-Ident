<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Form des Bestandsabgleichs je Instanz (#169, KONZEPT-BESTANDSABGLEICH BA17) und ein offener Antrag darauf. Nur erweitern
 * (AGENTS.md, zwei Instanzen); bestehende Instanzen fragen weiter mit Organisation.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('module_instances', function (Blueprint $t) {
            $t->string('account_form', 20)->default('organization');
            $t->string('form_request', 20)->nullable();
            $t->uuid('form_requested_by')->nullable();
            $t->string('form_requested_operator', 40)->nullable();
            $t->timestamp('form_requested_at')->nullable();
            $t->index('form_requested_by');
        }, [
            'account_form' => ['module_instances_account_form_check', "\"account_form\" in ('organization', 'account')"],
            'form_request' => ['module_instances_form_request_check', "\"form_request\" is null or \"form_request\" in ('organization', 'account')"],
        ], ['form_requested_by' => ['accounts', 'set null']]);
        // Vorgabe für neue Instanzen: bleibt, auch wenn die letzte Instanz des Moduls entfernt wird
        StrictSchema::addColumns('modules', function (Blueprint $t) {
            $t->string('account_form', 20)->default('organization');
        }, ['account_form' => ['modules_account_form_check', "\"account_form\" in ('organization', 'account')"]]);
    }

    public function down(): void
    {
        Schema::table('modules', fn (Blueprint $t) => $t->dropColumn('account_form'));
        Schema::table('module_instances', function (Blueprint $t) {
            $t->dropConstrainedForeignId('form_requested_by');
            $t->dropColumn(['account_form', 'form_request', 'form_requested_operator', 'form_requested_at']);
        });
    }
};
