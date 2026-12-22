<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passkey-Pflicht (#118, #130; KONZEPT-ANMELDUNG §3d PP7, PP10, PM4, PD4 bis PD9): Pflicht je Organisation und für
 * Plattformrollen, befristete Ausnahmen (nur Konto, Ende und handelnde Person, nie ein Grund), Stand der Durchsetzung
 * je Instanz und Rückfallmeldungen. Nur erweitern (zwei Instanzen, AGENTS.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('module_instances', 'passkey_state')) {
            StrictSchema::addColumns('module_instances', function (Blueprint $t) {
                $t->string('base_url', 255)->nullable();
                $t->string('oidc_client_id', 255)->nullable()->unique();
                $t->string('passkey_state', 10)->nullable();             // zuletzt gelesen; `none`: Feld fehlt
                $t->boolean('passkey_delivers')->default(true);          // Merkmal liefern (PD6, PD7)
                $t->timestamp('passkey_read_at')->nullable();            // letzte gültige Lesung
                $t->timestamp('passkey_tried_at')->nullable();
                $t->timestamp('passkey_lowered_at')->nullable();         // erste Lesung ohne Bedarf
                $t->string('passkey_epoch', 64)->nullable();             // Stand von Ident bei der Lesung (PD7)
            }, ['passkey_state' => ['module_instances_passkey_state_check', "\"passkey_state\" is null or \"passkey_state\" in ('none', 'off', 'ready', 'on')"]]);
        }

        if (! Schema::hasColumn('memberships', 'confirmed_at')) {
            // Beginn der Frist: erste Bestätigung und Beginn als Admin; leer bei alten Zeilen (dann `decided_at`)
            StrictSchema::addColumns('memberships', function (Blueprint $t) {
                $t->timestamp('confirmed_at')->nullable();
                $t->timestamp('admin_since')->nullable();
            });
        }

        Schema::create('passkey_policies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('scope', 36)->unique();   // Organisation oder `platform`
            $t->foreignUuid('organization_id')->nullable()->index()->constrained('organizations')->cascadeOnDelete();
            $t->boolean('active');
            $t->timestamp('enabled_at');         // erstes Einschalten; bleibt beim Aus- und Wiedereinschalten
            $t->unsignedInteger('grace_days');
            $t->string('order_reference', 100);
            $t->string('operator', 40);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
        });
        StrictSchema::harden('passkey_policies', [
            'passkey_policies_grace_check' => '"grace_days" between 7 and 90',
            'passkey_policies_scope_check' => '("scope" = \'platform\') = ("organization_id" is null)',
        ]);

        Schema::create('passkey_exemptions', function (Blueprint $t) {
            $t->uuid('account_id')->primary();
            $t->foreign('account_id')->references('id')->on('accounts')->cascadeOnDelete();
            $t->timestamp('until');
            $t->text('organizations');   // IDs der Organisationen, für die entschieden wurde (JSON)
            $t->foreignUuid('granted_by')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $t->string('operator', 40);
            $t->timestamps();
        });
        StrictSchema::harden('passkey_exemptions', [
            'passkey_exemptions_other_check' => '"granted_by" is null or "granted_by" <> "account_id"',
        ]);

        Schema::create('passkey_alerts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->index()->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('instance_id')->index()->constrained('module_instances')->cascadeOnDelete();
            $t->string('kind', 20);
            $t->string('state', 10)->nullable();
            $t->timestamp('created_at');
            $t->timestamp('done_at')->nullable();
        });
        StrictSchema::harden('passkey_alerts', [
            'passkey_alerts_kind_check' => "\"kind\" in ('lowered', 'unreachable', 'unreachable_long', 'not_enforcing')",
        ]);
    }

    public function down(): void
    {
        // Die Spalten der Instanzen und Zugehörigkeiten bleiben: SQLite müsste die Tabelle neu aufbauen und verlöre STRICT und die CHECK-Regeln.
        foreach (['passkey_alerts', 'passkey_exemptions', 'passkey_policies'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
