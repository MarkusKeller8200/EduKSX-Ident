<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Etappe 3 des Rollenmodells (#36, Rollenkonzept im Core 1.28): Register der Rechte (E24), Zuweisungen von
 * Funktionsrollen, Sicherheitsversion je Organisation und Modul mit ihrem Verlauf (E52, E62), Ursachen einer
 * Kontosperre und die Client-ID je Modul für den Claim Version 2 (E22). Nur erweitern (AGENTS.md, zwei Instanzen): neue Tabellen und eine nullbare
 * Spalte; die bisherigen Mitgliedschaften und Modulrollen (Claim Version 1) bleiben unverändert.
 *
 * Personendaten nur in `role_assignments` (Konto, Rolle, Geltungsbereiche, Gültigkeit, handelnde Konten). Zuweisungen
 * der Person folgen der Löschung des Kontos (cascade, Auflage A2); handelnde Konten werden entfernt (nullOnDelete).
 *
 * Datenmigration: Bestätigte Mitgliedschaften mit `org_role` = admin erhalten eine wirksame Zuweisung `org_admin` mit
 * Geltungsbereich ganze Organisation (S1–S10). Die Mitgliedschaft selbst bleibt die Wurzel `person`, keine Zuweisung.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Client-ID der Anwendung des Moduls in Zitadel: ordnet die Anmeldung dem Modul zu (E22)
        StrictSchema::addColumns('modules', function (Blueprint $t) {
            $t->string('oidc_client_id', 100)->nullable();
        });
        Schema::table('modules', fn (Blueprint $t) => $t->unique('oidc_client_id'));

        Schema::create('module_access_manifests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->string('fingerprint', 64);
            $t->json('access');
            $t->timestamp('approved_at')->nullable();
            $t->string('approved_by', 40)->nullable();   // Kürzel der Betreiberperson
            $t->timestamps();
            $t->unique(['module_id', 'fingerprint']);
        });
        StrictSchema::harden('module_access_manifests', [
            'module_access_manifests_fingerprint_check' => 'length("fingerprint") = 64',
        ]);

        Schema::create('role_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('function_role', 100);
            $t->json('scopes');
            $t->timestamp('valid_from');
            $t->timestamp('valid_until')->nullable();
            $t->string('basis', 100)->nullable();
            $t->string('state', 20);
            $t->foreignUuid('requested_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['account_id', 'organization_id', 'state']);
            $t->index(['organization_id', 'state']);
            $t->index('requested_by');
            $t->index('approved_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('role_assignments', [
            'role_assignments_state_check' => "\"state\" in ('requested', 'active', 'suspended', 'revoked', 'rejected')",
            'role_assignments_role_check' => 'length("function_role") between 1 and 100',
            'role_assignments_basis_check' => '"basis" is null or length("basis") between 1 and 100',
            'role_assignments_order_check' => 'length("order_reference") between 1 and 100',
            'role_assignments_period_check' => '"valid_until" is null or "valid_until" > "valid_from"',
        ]);

        Schema::create('access_versions', function (Blueprint $t) {
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('module', 16);
            $t->unsignedBigInteger('security_version')->default(0);
            // kleinste Version, ab der der Verlauf lückenlos vorliegt; ältere `since` erhalten den vollständigen Stand
            $t->unsignedBigInteger('floor_version')->default(0);
            $t->timestamps();
            $t->primary(['organization_id', 'module']);
        });
        StrictSchema::harden('access_versions', []);

        Schema::create('access_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('module', 16);
            $t->unsignedBigInteger('security_version');
            $t->string('kind', 20);
            $t->string('effect', 20);
            $t->string('ref', 255);
            $t->timestamp('effective_at');
            $t->unique(['organization_id', 'module', 'security_version', 'kind', 'ref']);
            $t->index(['organization_id', 'module', 'kind', 'ref']);
            $t->index('effective_at');
        });
        StrictSchema::harden('access_changes', [
            'access_changes_kind_check' => "\"kind\" in ('account', 'assignment', 'role', 'module')",
            'access_changes_effect_check' => "\"effect\" in ('locked', 'unlocked', 'revoked')",
        ]);

        // Ursachen einer Kontosperre aus Zitadel (deaktiviert, Passwortsperre): Freigabe erst, wenn keine mehr besteht
        Schema::create('account_locks', function (Blueprint $t) {
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('cause', 20);
            $t->timestamp('created_at');
            $t->primary(['account_id', 'cause']);
        });
        StrictSchema::harden('account_locks', [
            'account_locks_cause_check' => "\"cause\" in ('deactivated', 'locked')",
        ]);

        $now = now();
        DB::table('memberships')->where('status', 'confirmed')->where('org_role', 'admin')->orderBy('id')
            ->each(function (object $m) use ($now) {
                DB::table('role_assignments')->insert([
                    'id' => (string) Str::uuid7(),
                    'organization_id' => $m->organization_id,
                    'account_id' => $m->account_id,
                    'function_role' => 'org_admin',
                    'scopes' => json_encode(['organization' => strtolower((string) $m->organization_id)]),
                    'valid_from' => $m->decided_at ?? $now,
                    'state' => 'active',
                    'decided_at' => $m->decided_at ?? $now,
                    'order_reference' => 'migration-36',
                    'operator' => 'migration',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_locks');
        Schema::dropIfExists('access_changes');
        Schema::dropIfExists('access_versions');
        Schema::dropIfExists('role_assignments');
        Schema::dropIfExists('module_access_manifests');
        Schema::table('modules', function (Blueprint $t) {
            $t->dropUnique(['oidc_client_id']);
            $t->dropColumn('oidc_client_id');
        });
    }
};
