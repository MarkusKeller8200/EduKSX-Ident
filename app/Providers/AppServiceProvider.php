<?php

namespace App\Providers;

use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Data\DataClasses;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        self::defineDataClasses();
    }

    /**
     * Datenklassen der Tabellen von Ident (DB-Standard B2, #26). Kennungen und Angaben zur Person sind
     * personenbezogen; Organisationen, Kürzel, Zugehörigkeiten und Rollen intern bzw. öffentlich.
     */
    public static function defineDataClasses(): void
    {
        $i = DataClass::Internal;
        $timestamps = ['created_at' => $i, 'updated_at' => $i];

        DataClasses::define([
            'organizations' => ['id' => $i, 'name' => DataClass::Public, 'canton' => DataClass::Public,
                'lock_version' => $i] + $timestamps,
            'organization_aliases' => ['id' => $i, 'organization_id' => $i, 'alias' => DataClass::Public,
                'alias_normalized' => DataClass::Public] + $timestamps,
            'accounts' => ['id' => $i, 'issuer' => $i, 'subject' => DataClass::Personal,
                'edulog_tech_id' => DataClass::Personal, 'display_name' => DataClass::Personal,
                'email' => DataClass::Personal, 'lock_version' => $i] + $timestamps,
            'memberships' => ['id' => $i, 'account_id' => $i, 'organization_id' => $i, 'status' => $i,
                'org_role' => $i, 'source' => $i, 'decided_by' => $i, 'decided_at' => $i, 'lock_version' => $i,
                // keine Spalte: Modulrollen vorher/nachher als ein Eintrag in der Historie (#13)
                'module_roles' => $i] + $timestamps,
            'module_roles' => ['id' => $i, 'membership_id' => $i, 'module' => $i, 'role' => $i] + $timestamps,
            // Wiederholschutz (#54): nur Prüfwert, Ziel und Ablauf, keine Inhalte
            'signed_callbacks' => ['fingerprint' => $i, 'target' => $i, 'expires_at' => $i],
            // Modulverzeichnis (#8): keine Personendaten; Signaturschlüssel geheim (verschlüsselt gespeichert)
            'modules' => ['id' => $i, 'module_key' => $i, 'base_url' => $i, 'webhook_url' => $i,
                'signing_key' => DataClass::Secret, 'signing_key_previous' => DataClass::Secret, 'active' => $i,
                'manifest' => DataClass::Public, 'manifest_fetched_at' => $i, 'signing_key_rotated_at' => $i, 'lock_version' => $i] + $timestamps,
            // Ausgangswarteschlange (#9): Ereignisse tragen nur IDs, darunter die pseudonyme Kennung `sub`
            'outbox_events' => ['id' => $i, 'type' => $i, 'subject' => DataClass::Personal, 'payload' => DataClass::Personal] + $timestamps,
            'event_deliveries' => ['id' => $i, 'event_id' => $i, 'module_id' => $i, 'status' => $i, 'attempts' => $i,
                'next_attempt_at' => $i, 'last_status' => $i, 'last_error' => $i, 'delivered_at' => $i] + $timestamps,
        ]);
    }
}
