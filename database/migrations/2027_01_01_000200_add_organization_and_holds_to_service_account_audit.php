<?php

use EduKSX\Core\Database\StrictSchema;
use EduKSX\Core\Security\SecurityHolds;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * eduksx/core: Einsicht der Schule und Halt im Protokoll der Servicekonten (EduKSX-Architektur KONZEPT-ROLLEN §8i DT7; #301, #558).
 *
 * - `organization_id`: Organisation des Zugriffs als eigene Spalte, bisher nur in den Angaben; bestehende Einträge werden ergänzt.
 * - `service_account_audit_holds`: Einträge zu besonders schützenswerten Daten, die ein Halt ({@see SecurityHolds})
 *   vor dem Löschen schützt. Hilfstabelle ohne Fachdaten.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-service-account-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_account_audit')) {
            return;
        }
        if (! Schema::hasColumn('service_account_audit', 'organization_id')) {
            StrictSchema::addColumns('service_account_audit', function (Blueprint $t) {
                $t->uuid('organization_id')->nullable();
            }, []);
            Schema::table('service_account_audit', function (Blueprint $t) {
                $t->index(['organization_id', 'created_at'], 'service_account_audit_organization_index');
            });
            DB::table('service_account_audit')->whereNotNull('details')->orderBy('id')->chunkById(500, function ($rows): void {
                $found = [];
                foreach ($rows as $row) {
                    $details = json_decode((string) $row->details, true);
                    $organization = is_array($details) ? ($details['organization'] ?? $details['organization_id'] ?? null) : null;   // zweiter Schlüssel: Zuordnungen von Ident
                    if (is_string($organization) && Str::isUuid($organization)) {
                        $found[strtolower($organization)][] = $row->id;
                    }
                }
                foreach ($found as $organization => $ids) {
                    DB::table('service_account_audit')->whereIn('id', $ids)->update(['organization_id' => $organization]);
                }
            });
        }
        if (! Schema::hasTable('service_account_audit_holds')) {
            Schema::create('service_account_audit_holds', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id')->index('service_account_audit_holds_organization_index');
                $t->uuid('security_hold_id');   // ohne Fremdschlüssel: das Sicherheitsprotokoll hat eigene Migrationen
                $t->foreignId('service_account_audit_id')->constrained('service_account_audit')->restrictOnDelete();
                $t->timestamps();
                $t->unique(['security_hold_id', 'service_account_audit_id'], 'service_account_audit_holds_unique');
                $t->index('service_account_audit_id', 'service_account_audit_holds_audit_index');
            });
            StrictSchema::harden('service_account_audit_holds');   // fehlt in der Vorlage des Core 0.19.0; der Konformitätstest verlangt es (DB-Standard A4)
            StrictSchema::comment('service_account_audit_holds');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_account_audit_holds');
        if (Schema::hasColumn('service_account_audit', 'organization_id')) {
            Schema::table('service_account_audit', function (Blueprint $t) {
                $t->dropIndex('service_account_audit_organization_index');
                $t->dropColumn('organization_id');
            });
        }
    }
};
