<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plattformrollen und Sperrstand der Plattform (#36 T8; Rollenkonzept R45, E41, E61, E62, E64, E87, E88): eigener
 * Kontext ohne Organisation, darum eigene Tabellen neben `role_assignments`, `access_versions` und `access_changes`.
 * Nur neue Tabellen (AGENTS.md, zwei Instanzen).
 *
 * Personenbezug nur über Konten: Die Zuweisung folgt der Löschung des Kontos (cascade, Auflage A2), handelnde Konten
 * werden entfernt (nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('role', 100);
            $t->string('tier', 10);
            $t->string('state', 20);
            $t->timestamp('valid_from');
            $t->timestamp('valid_until');
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('requested_operator', 40);
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->foreignUuid('sighted_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('sighted_at')->nullable();
            $t->foreignUuid('reviewed_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['account_id', 'module_id', 'state']);
            $t->index(['module_id', 'state']);
            $t->index('requested_by');
            $t->index('approved_by');
            $t->index('sighted_by');
            $t->index('reviewed_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('platform_assignments', [
            'platform_assignments_state_check' => "\"state\" in ('requested', 'active', 'suspended', 'revoked', 'rejected')",
            'platform_assignments_tier_check' => "\"tier\" in ('standard', 'light')",
            'platform_assignments_role_check' => 'length("role") between 1 and 100',
            'platform_assignments_order_check' => 'length("order_reference") between 1 and 100',
            'platform_assignments_period_check' => '"valid_until" > "valid_from"',
        ]);

        Schema::create('platform_access_versions', function (Blueprint $t) {
            $t->string('module', 16)->primary();
            $t->unsignedBigInteger('security_version')->default(0);
            $t->unsignedBigInteger('floor_version')->default(0);
            $t->timestamps();
        });
        StrictSchema::harden('platform_access_versions', []);

        Schema::create('platform_access_changes', function (Blueprint $t) {
            $t->id();
            $t->string('module', 16);
            $t->unsignedBigInteger('security_version');
            $t->string('kind', 20);
            $t->string('effect', 20);
            $t->string('ref', 255);
            $t->timestamp('effective_at');
            $t->unique(['module', 'security_version', 'kind', 'ref']);
            $t->index(['module', 'kind', 'ref']);
            $t->index('effective_at');
        });
        StrictSchema::harden('platform_access_changes', [
            'platform_access_changes_kind_check' => "\"kind\" in ('account', 'assignment', 'configuration')",
            'platform_access_changes_effect_check' => "\"effect\" in ('locked', 'unlocked', 'revoked', 'replaced')",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_access_changes');
        Schema::dropIfExists('platform_access_versions');
        Schema::dropIfExists('platform_assignments');
    }
};
