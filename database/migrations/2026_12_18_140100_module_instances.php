<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instanzen der Module mit eigenem Dienst-Token (#91, Bestandsabgleich BA5) und ihre Organisationen (BA9). Eine Instanz
 * ist genau ein Servicekonto aus eduksx/core; gesperrt wird über dessen Status. Kein Personenbezug.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_instances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // Modul erst löschen, wenn seine Instanzen entfernt sind (Tokens widerrufen, Servicekonto gesperrt)
            $t->foreignUuid('module_id')->index()->constrained('modules')->restrictOnDelete();
            $t->foreignUuid('service_account_id')->unique()->constrained('service_accounts')->restrictOnDelete();
            $t->string('name', 60)->unique();
            $t->timestamps();
        });
        Schema::create('module_instance_organizations', function (Blueprint $t) {
            $t->foreignUuid('instance_id')->constrained('module_instances')->cascadeOnDelete();
            $t->foreignUuid('organization_id')->index()->constrained('organizations')->cascadeOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->primary(['instance_id', 'organization_id']);
        });
        StrictSchema::harden('module_instances', []);
        StrictSchema::harden('module_instance_organizations', []);
    }

    public function down(): void
    {
        Schema::dropIfExists('module_instance_organizations');
        Schema::dropIfExists('module_instances');
    }
};
