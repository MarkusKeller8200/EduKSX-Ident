<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rollen eines Moduls, im Modul vergeben und in Ident gespeichert (#183; Architektur KONZEPT-ROLLEN §8m). Nur neue Tabellen,
 * eine leerbare Spalte und eine weitere Art von Meldeaufträgen (zwei Instanzen, AGENTS.md).
 *
 * Personenbezug nur über Konten: Was eine Person betrifft, folgt der Löschung ihres Kontos (cascade); handelnde und
 * bestätigende Konten werden entfernt (nullOnDelete, VM14).
 */
return new class extends Migration
{
    private const KINDS = "\"kind\" IN ('granted', 'withdrawn', 'min_staffing', 'review_due', 'review_overdue', 'review_escalated')";

    private const KINDS_MODULE = "\"kind\" IN ('granted', 'withdrawn', 'min_staffing', 'review_due', 'review_overdue', 'review_escalated', 'module_roles', 'module_roles_limit')";

    public function up(): void
    {
        // Freigabe der Schule (VM3, VM4, VM19): vergebbare Rollen, vergebende Funktionen, Aufgabe, Auftrag; leer = nicht freigegeben
        StrictSchema::addColumns('access_configurations', function (Blueprint $t) {
            $t->json('assignable_release')->nullable();
        });

        Schema::create('module_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('role', 100);
            $t->string('state', 20);
            $t->uuid('token_id')->unique();   // Kennung im Token; wechselt, wenn der Sperrstand sofort wirken muss
            $t->boolean('second_person')->default(false);   // von einer zweiten Person bestätigt
            $t->timestamp('valid_from')->nullable();   // leer beim Antrag
            $t->timestamp('valid_until');
            $t->foreignUuid('granted_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 30)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['organization_id', 'module_id', 'state']);
            $t->index('module_id');
            $t->index('account_id');
            $t->index('granted_by');
            $t->index('approved_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('module_assignments', [
            'module_assignments_state_check' => "\"state\" in ('requested', 'active', 'resting', 'ended', 'rejected')",
            'module_assignments_second_person_check' => '"second_person" in (0, 1)',
        ]);
        DB::statement("create unique index module_assignments_running_unique on module_assignments (organization_id, module_id, account_id, role) where state in ('active', 'resting')");
        DB::statement("create unique index module_assignments_request_unique on module_assignments (organization_id, module_id, account_id, role) where state = 'requested'");

        Schema::create('role_suspensions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('role', 100);
            $t->string('reason', 30);
            $t->string('state', 20);
            $t->timestamp('since')->nullable();   // leer beim Antrag
            $t->timestamp('until');
            $t->foreignUuid('suspended_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->foreignUuid('approved_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 30)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['organization_id', 'module_id', 'state']);
            $t->index('module_id');
            $t->index('account_id');
            $t->index('suspended_by');
            $t->index('approved_by');
            $t->index('ended_at');
        });
        StrictSchema::harden('role_suspensions', [
            'role_suspensions_state_check' => "\"state\" in ('requested', 'active', 'ended', 'rejected')",
            'role_suspensions_reason_check' => "\"reason\" in ('task_paused', 'long_absence', 'responsibility_unclear', 'requested_by_person')",
        ]);
        DB::statement("create unique index role_suspensions_active_unique on role_suspensions (organization_id, module_id, account_id, role) where state = 'active'");
        DB::statement("create unique index role_suspensions_request_unique on role_suspensions (organization_id, module_id, account_id, role) where state = 'requested'");

        // Schritte aus dem Modul, bis die Schule sie gesichtet hat (VM13), und die Höchstzahl je Tag (VM10)
        Schema::create('module_role_acts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('modules')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->foreignUuid('actor_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->string('role', 100);
            $t->string('kind', 20);
            $t->timestamp('created_at');
            $t->timestamp('sighted_at')->nullable();
            $t->foreignUuid('sighted_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->index(['organization_id', 'module_id', 'sighted_at']);
            $t->index('module_id');
            $t->index('account_id');
            $t->index(['actor_id', 'created_at']);
            $t->index('sighted_by');
        });
        StrictSchema::harden('module_role_acts', [
            'module_role_acts_kind_check' => "\"kind\" in ('assigned', 'requested', 'revoked', 'suspended', 'suspend_requested', 'resumed')",
        ]);

        // Rückblick von 12 Monaten (VM5, VM10) ohne Rolle, Modul und handelnde Person: nur ein Prüfwert mit Schlüssel
        Schema::create('module_role_traces', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('fingerprint', 64);
            $t->date('noted_on');
            $t->unique(['account_id', 'fingerprint']);
            $t->index('noted_on');
        });
        StrictSchema::harden('module_role_traces', ['module_role_traces_fingerprint_check' => 'length("fingerprint") = 64']);

        // Kennung einer Zuweisung im Token eines Moduls, sobald sie von der Zuweisungs-ID abweicht (Aussetzen, VM10)
        Schema::create('assignment_token_ids', function (Blueprint $t) {
            $t->foreignUuid('assignment_id')->constrained('role_assignments')->cascadeOnDelete();
            $t->string('module', 16);
            $t->uuid('token_id')->unique();
            $t->timestamp('created_at');
            $t->primary(['assignment_id', 'module']);
        });
        StrictSchema::harden('assignment_token_ids', []);

        StrictSchema::replaceChecks('access_notices', ['access_notices_kind_check' => self::KINDS_MODULE]);
    }

    public function down(): void
    {
        DB::table('access_notices')->where('kind', 'like', 'module_roles%')->delete();
        StrictSchema::replaceChecks('access_notices', ['access_notices_kind_check' => self::KINDS]);
        foreach (['assignment_token_ids', 'module_role_traces', 'module_role_acts', 'role_suspensions', 'module_assignments'] as $table) {
            Schema::dropIfExists($table);
        }
        // die leere Spalte bleibt: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln
    }
};
