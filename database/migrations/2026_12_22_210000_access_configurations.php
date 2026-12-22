<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anpassung durch die Schule (#36 T6; Rollenkonzept «Anpassung durch die Schule», R4, R11, R15, R30, R31, R39, R40, E74):
 * Berechtigungskonfiguration je Organisation und Modul mit ihren Zuständen, eigene Rollen je Organisation und die Meldung
 * einer neuen Konfigurationsversion im Sperrstand. Nur erweitern (zwei Instanzen, AGENTS.md).
 *
 * Personenbezug nur über die handelnden Konten (nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_configurations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->unsignedInteger('base_version');   // veröffentlichte Version, auf der der Entwurf beruht; 0 = Vorlage
            $t->string('state', 20);
            $t->json('content');                    // Abweichungen von der Vorlage: Funktionsrolle → Modulrollen
            $t->json('released');                   // freigegebener Stand des Manifests (ManifestRelease::snapshot)
            $t->boolean('accepts_update')->default(false);
            $t->boolean('needs_approval')->default(true);
            $t->string('binding', 64)->nullable();  // woran Validierung und Freigabe gebunden sind (R40)
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['organization_id', 'module_id', 'version']);
            $t->index('module_id');
            $t->index('requested_by');
            $t->index('approved_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('access_configurations', [
            'access_configurations_state_check' => "\"state\" in ('draft', 'validated', 'submitted', 'approved', 'published', 'rejected', 'superseded')",
            'access_configurations_order_check' => 'length("order_reference") between 1 and 100',
        ]);
        // höchstens eine veröffentlichte Version je Organisation und Modul (R39)
        DB::statement("create unique index access_configurations_published_unique on access_configurations (organization_id, module_id) where state = 'published'");

        Schema::create('custom_roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('role_key', 120);
            $t->string('parent', 120);
            $t->string('name', 100);
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('archived_at')->nullable();   // der Schlüssel bleibt vergeben (R24)
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['organization_id', 'role_key']);
            $t->index('requested_by');
        });
        StrictSchema::harden('custom_roles', [
            'custom_roles_key_check' => "\"role_key\" like 'org.%'",
            'custom_roles_order_check' => 'length("order_reference") between 1 and 100',
        ]);

        StrictSchema::replaceChecks('access_changes', [
            'access_changes_kind_check' => "\"kind\" in ('account', 'assignment', 'role', 'module', 'configuration')",
            'access_changes_effect_check' => "\"effect\" in ('locked', 'unlocked', 'revoked', 'replaced')",
        ]);
    }

    public function down(): void
    {
        DB::table('access_changes')->where('kind', 'configuration')->delete();
        StrictSchema::replaceChecks('access_changes', [
            'access_changes_kind_check' => "\"kind\" in ('account', 'assignment', 'role', 'module')",
            'access_changes_effect_check' => "\"effect\" in ('locked', 'unlocked', 'revoked')",
        ]);
        Schema::dropIfExists('custom_roles');
        Schema::dropIfExists('access_configurations');
    }
};
