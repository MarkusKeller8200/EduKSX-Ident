<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modulverzeichnis (#8, Plattform S4 und S5): angeschlossene Module mit Basisadresse, Webhook-Ziel, Signaturschlüsseln
 * (verschlüsselt; beim Wechsel gelten zwei) und dem zuletzt geprüften Steckbrief. Keine Personendaten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('module_key', 16)->unique();
            $t->string('base_url', 255);
            $t->string('webhook_url', 255)->nullable();
            $t->text('signing_key');
            $t->text('signing_key_previous')->nullable();
            $t->boolean('active')->default(true);
            $t->text('manifest')->nullable();
            $t->timestamp('manifest_fetched_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
        });
        StrictSchema::harden('modules', [
            'modules_module_key_check' => 'length("module_key") between 2 and 16 and "module_key" = lower("module_key")',
            'modules_base_url_check' => 'length("base_url") between 8 and 255',
            'modules_active_check' => '"active" in (0, 1)',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('modules');
    }
};
