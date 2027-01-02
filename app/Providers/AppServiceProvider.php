<?php

namespace App\Providers;

use App\Access\OrganizationAccess;
use App\Accounts\DeletionRegister;
use App\Accounts\RegisterGuard;
use App\Instances\OperatorActor;
use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Platform\Health;
use EduKSX\Core\Platform\HealthResult;
use EduKSX\Core\Security\SecurityHoldOverdue;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(OrganizationAccess::class);   // eine je Anfrage: Listen lesen Manifeste und Freigaben nur einmal
        // Planer im Container (#144): Das Startskript nennt einen Kanal, der die Meldungen geplanter Befehle ins Protokoll
        // des Containers bringt. Zur Laufzeit gelesen, nicht aus dem Zwischenspeicher der Einstellungen: Ein Befehl über
        // `docker exec` hat den Kanal nicht und schreibt wie bisher nach stderr
        $stream = getenv('LOG_STDERR_STREAM');
        if (is_string($stream) && preg_match('#^php://fd/[3-9]$#', $stream) === 1) {
            config(['logging.channels.stderr.handler_with.stream' => $stream]);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Bestätigung des ersten Organisations-Admins (#36, E54): je Adresse, zusätzlich zur Sperre nach Fehlversuchen im Core
        RateLimiter::for('first-admin', fn (Request $request) => Limit::perMinute(20)->by((string) $request->ip()));
        // Bestätigungsseite für Rollen im Modul (#183): je Adresse; jeder Vorgang gilt ohnehin nur 10 Minuten
        RateLimiter::for('module-role', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));

        self::defineDataClasses();
        // Löschregister angewendet und lesbar (#84, L5): sonst «fail» und 503 auf /health; Meldungen nur feste Texte
        Health::register('deletion_register', fn () => match (app(RegisterGuard::class)->status()) {
            RegisterGuard::OK => app()->isProduction() && app(DeletionRegister::class)->startsWithLegacy()
                ? HealthResult::degraded('Klartextzeilen im Löschregister: encrypt-legacy ausführen.') : HealthResult::ok(),
            RegisterGuard::PENDING => HealthResult::fail('Löschregister nicht angewendet.'),
            default => HealthResult::fail('Löschregister fehlt, ist unlesbar oder der Schlüssel passt nicht.'),
        });
        // Servicekonten der Modulinstanzen (#91): nur die Betreiberperson im Befehl, nie ein Konto aus der Anmeldung
        Gate::define('ident.operate', fn (?object $user = null): bool => $user instanceof OperatorActor);
        // überfälliger Halt auf dem Sicherheitsprotokoll (#96, F78 b): Stufe «error» erscheint im Morgenbericht des
        // Betriebs (wie #88); nur IDs und Datum, keine Geschäftsnummer, keine Namen
        Event::listen(SecurityHoldOverdue::class, fn (SecurityHoldOverdue $e) => Log::error('ident.security_hold.overdue',
            ['organization' => $e->organizationId, 'hold' => $e->holdId, 'review_on' => $e->reviewOn]));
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
                'portal_enabled_at' => $i, 'privacy_notice_url' => DataClass::Public, 'privacy_notice_version' => DataClass::Public, 'kind' => DataClass::Public, 'transition_listed_at' => $i, 'lock_version' => $i] + $timestamps,
            'organization_aliases' => ['id' => $i, 'organization_id' => $i, 'alias' => DataClass::Public,
                'alias_normalized' => DataClass::Public] + $timestamps,
            'accounts' => ['id' => $i, 'issuer' => $i, 'subject' => DataClass::Personal,
                'edulog_tech_id' => DataClass::Personal, 'display_name' => DataClass::Personal,
                'email' => DataClass::Personal, 'email_confirmed_at' => $i, 'unassigned_since' => $i, 'lock_version' => $i] + $timestamps,
            // Einladungen (#152, EL8): Adresse verschlüsselt, Hash mit Schlüssel; beides leer, sobald die Einladung endet (EL9)
            'invitations' => ['id' => $i, 'organization_id' => $i, 'email' => DataClass::Personal, 'email_hash' => DataClass::Personal, 'token_hash' => DataClass::Secret,
                'state' => $i, 'invited_by' => $i, 'by_operator' => $i, 'accepted_by' => $i, 'notice_version' => $i, 'address_match' => $i, 'noted_role' => $i, 'expires_at' => $i, 'decided_at' => $i, 'lock_version' => $i] + $timestamps,
            'memberships' => ['id' => $i, 'account_id' => $i, 'organization_id' => $i, 'status' => $i,
                'org_role' => $i, 'source' => $i, 'decided_by' => $i, 'decided_at' => $i, 'confirmed_at' => $i, 'admin_since' => $i, 'valid_until' => $i, 'kept_at' => $i, 'lock_version' => $i,
                // keine Spalte: Modulrollen vorher/nachher als ein Eintrag in der Historie (#13)
                'module_roles' => $i] + $timestamps,
            'membership_removals' => ['id' => $i, 'organization_id' => $i, 'state' => $i, 'membership_ids' => $i, 'people' => $i, 'requested_by' => $i, 'decided_by' => $i, 'decided_at' => $i, 'lock_version' => $i] + $timestamps,
            'module_roles' => ['id' => $i, 'membership_id' => $i, 'module' => $i, 'role' => $i] + $timestamps,
            // Wiederholschutz (#54): nur Prüfwert, Ziel und Ablauf, keine Inhalte
            'signed_callbacks' => ['fingerprint' => $i, 'target' => $i, 'expires_at' => $i],
            // Modulverzeichnis (#8): keine Personendaten; Signaturschlüssel geheim (verschlüsselt gespeichert)
            'modules' => ['id' => $i, 'module_key' => $i, 'base_url' => $i, 'webhook_url' => $i,
                'signing_key' => DataClass::Secret, 'signing_key_previous' => DataClass::Secret, 'active' => $i,
                'manifest' => DataClass::Public, 'manifest_fetched_at' => $i, 'signing_key_rotated_at' => $i, 'oidc_client_id' => $i, 'account_form' => $i, 'key_pending' => $i, 'lock_version' => $i] + $timestamps,
            // Register der Rechte (#36, E24): Manifest wie im öffentlichen Steckbrief, Freigabe mit Betreiberkürzel
            'module_access_manifests' => ['requested_by' => $i, 'requested_operator' => $i, 'requested_at' => $i, 'requested_against' => $i, 'id' => $i, 'module_id' => $i, 'fingerprint' => $i, 'access' => DataClass::Public,
                'approved_at' => $i, 'approved_by' => $i] + $timestamps,
            // Zuweisungen (#36): Bezug zur Person nur über die Konto-ID wie bei den Zugehörigkeiten; Grundlage und Auftrag
            // nur als Referenz (A3, A6), Geltungsbereiche nur als technische IDs, nie `pupil` oder `relation` (A1)
            'role_assignments' => ['id' => $i, 'sending_organization_id' => $i, 'transition_sending_id' => $i, 'transition_claim_id' => $i, 'unbound_confirmed_at' => $i, 'organization_id' => $i, 'account_id' => $i, 'function_role' => $i,
                'scopes' => $i, 'valid_from' => $i, 'valid_until' => $i, 'basis' => $i, 'state' => $i, 'requested_by' => $i,
                'approved_by' => $i, 'decided_at' => $i, 'resumed_at' => $i, 'ended_at' => $i, 'order_reference' => $i, 'operator' => $i,
                'reviewed_at' => $i, 'reviewed_by' => $i, 'review_reported_at' => $i, 'lock_version' => $i] + $timestamps,
            // Übertritt (#37, UT2): nur Kennungen aus der Registry; Einzelfälle sind Pseudonyme von Kindern (UT7)
            'transitions' => ['id' => $i, 'organization_id' => $i, 'school_year' => $i, 'state' => $i, 'sequence' => $i, 'sending_organizations' => $i,
                'classes' => $i, 'single_cases' => DataClass::Personal, 'closed_at' => $i] + $timestamps,
            // Einlösecodes nur als Hashwert, Übergaben höchstens 10 Minuten (#37, UT14): Subjekte und Einzelfälle sind Pseudonyme
            'transition_claims' => ['id' => $i, 'transition_id' => $i, 'claim_id' => $i, 'claim_hash' => DataClass::Secret, 'state' => $i, 'account_id' => $i, 'expires_at' => $i] + $timestamps,
            'transition_transfers' => ['id' => $i, 'transition_id' => $i, 'instance_id' => $i, 'nonce' => $i, 'entries' => DataClass::Personal, 'expires_at' => $i] + $timestamps,
            // Anpassung durch die Schule (#36 T6): Zuordnung je Modul und eigene Rollen; Personenbezug nur über handelnde Konten
            'access_configurations' => ['id' => $i, 'organization_id' => $i, 'module_id' => $i, 'version' => $i, 'base_version' => $i,
                'state' => $i, 'content' => $i, 'released' => $i, 'access_release' => $i, 'assignable_release' => $i, 'accepts_update' => $i, 'needs_approval' => $i, 'binding' => $i,
                'requested_by' => $i, 'approved_by' => $i, 'approved_at' => $i, 'published_at' => $i, 'ended_at' => $i,
                'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            'custom_roles' => ['id' => $i, 'organization_id' => $i, 'role_key' => $i, 'parent' => $i, 'name' => $i, 'requested_by' => $i,
                'archived_at' => $i, 'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            // Im Modul vergebene Rollen und Aussetzungen (#183): Bezug zur Person nur über Konten; Grund nur aus der festen Liste
            'module_assignments' => ['id' => $i, 'organization_id' => $i, 'module_id' => $i, 'account_id' => $i, 'role' => $i, 'state' => $i, 'token_id' => $i,
                'second_person' => $i, 'valid_from' => $i, 'valid_until' => $i, 'granted_by' => $i, 'approved_by' => $i, 'decided_at' => $i, 'ended_at' => $i,
                'end_reason' => $i, 'lock_version' => $i] + $timestamps,
            'role_suspensions' => ['id' => $i, 'organization_id' => $i, 'module_id' => $i, 'account_id' => $i, 'role' => $i, 'reason' => DataClass::Personal, 'state' => $i,
                'since' => $i, 'until' => $i, 'suspended_by' => $i, 'approved_by' => $i, 'ended_at' => $i, 'end_reason' => $i, 'lock_version' => $i] + $timestamps,
            'module_role_acts' => ['id' => $i, 'organization_id' => $i, 'module_id' => $i, 'account_id' => $i, 'actor_id' => $i, 'role' => $i, 'kind' => $i,
                'created_at' => $i, 'sighted_at' => $i, 'sighted_by' => $i],
            'module_role_steps' => ['id' => $i, 'instance_id' => $i, 'organization_id' => $i, 'actor_id' => $i, 'account_id' => $i, 'role' => $i, 'action' => $i, 'until' => $i,
                'reason' => DataClass::Personal, 'return_path' => $i, 'outcome' => $i, 'state_hash' => $i, 'browser_hash' => $i, 'login_started_at' => $i,
                'authenticated_at' => $i, 'expires_at' => $i, 'created_at' => $i],
            'module_role_traces' => ['id' => $i, 'account_id' => $i, 'kind' => $i, 'school' => $i, 'fingerprint' => $i, 'noted_on' => $i],
            'module_role_sessions' => ['account_id' => $i, 'module_id' => $i, 'organization_id' => $i, 'delivered_at' => $i],
            // Lokal geführte Rollen eines Moduls als Vorschläge (#159): Übergaben höchstens 10 Minuten, danach Vorschläge bzw. Merker
            'access_proposal_openings' => ['id' => $i, 'organization_id' => $i, 'module_id' => $i, 'order_reference' => $i, 'operator' => $i] + $timestamps,
            'access_proposal_transfers' => ['id' => $i, 'organization_id' => $i, 'instance_id' => $i, 'nonce' => $i, 'entries' => DataClass::Personal, 'expires_at' => $i] + $timestamps,
            'access_proposals' => ['id' => $i, 'organization_id' => $i, 'module_id' => $i, 'account_id' => $i, 'role' => $i, 'state' => $i, 'valid_until' => $i,
                'lapses' => $i, 'assignment_id' => $i, 'expires_at' => $i] + $timestamps,
            'assignment_token_ids' => ['assignment_id' => $i, 'module' => $i, 'token_id' => $i, 'created_at' => $i],
            // Sperrstand (#36, E52): Versionen und Verlauf; `ref` ist bei Konten das `sub` (pseudonyme Kennung)
            'access_versions' => ['organization_id' => $i, 'module' => $i, 'security_version' => $i, 'floor_version' => $i] + $timestamps,
            'access_changes' => ['id' => $i, 'organization_id' => $i, 'module' => $i, 'security_version' => $i, 'kind' => $i,
                'effect' => $i, 'ref' => DataClass::Personal, 'effective_at' => $i],
            // Plattformrollen (#36 T8, E41, E88) und Sperrstand der Plattform (E62), wie oben ohne Organisation
            'platform_assignments' => ['id' => $i, 'module_id' => $i, 'account_id' => $i, 'role' => $i, 'tier' => $i, 'state' => $i,
                'valid_from' => $i, 'valid_until' => $i, 'requested_by' => $i, 'requested_operator' => $i, 'approved_by' => $i,
                'decided_at' => $i, 'resumed_at' => $i, 'sighted_by' => $i, 'sighted_at' => $i, 'reviewed_by' => $i, 'reviewed_at' => $i, 'ended_at' => $i,
                'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            // Betreiberpersonen aus dem Portal (#188): Kürzel, beide handelnden Personen und Auftrag
            'portal_operators' => ['id' => $i, 'account_id' => $i, 'code' => $i, 'state' => $i, 'requested_by' => $i, 'requested_operator' => $i, 'approved_by' => $i, 'approved_operator' => $i,
                'decided_at' => $i, 'ended_at' => $i, 'order_reference' => $i, 'lock_version' => $i] + $timestamps,
            // Rechte der Dienste (#132): Dienstkonten sind keine Personen; Personenbezug nur über handelnde Konten, nie ein Geheimnis
            'client_bindings' => ['id' => $i, 'client_id' => $i, 'instance_id' => $i, 'module_id' => $i, 'organization_id' => $i, 'bound_organization' => $i,
                'state' => $i, 'requested_by' => $i, 'requested_operator' => $i, 'approved_by' => $i, 'decided_at' => $i, 'ended_at' => $i,
                'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            'client_permits' => ['id' => $i, 'client_id' => $i, 'kind' => $i, 'state' => $i, 'school_consent' => $i, 'requested_by' => $i, 'requested_operator' => $i, 'order_reference' => $i, 'operator' => $i] + $timestamps,
            'login_service_clients' => ['id' => $i, 'client_id' => $i, 'label' => $i, 'purpose' => $i, 'state' => $i, 'requested_by' => $i, 'requested_operator' => $i, 'requested_at' => $i, 'order_reference' => $i, 'operator' => $i] + $timestamps,
            'unlisted_client_requests' => ['client_id' => $i, 'day' => $i, 'requests' => $i],
            'service_grants' => ['id' => $i, 'name' => $i, 'issuer' => $i, 'subject' => $i, 'module_id' => $i, 'organization_id' => $i, 'scopes' => $i,
                'state' => $i, 'valid_until' => $i, 'requested_by' => $i, 'requested_operator' => $i, 'approved_by' => $i, 'release_reference' => $i,
                'decided_at' => $i, 'ended_at' => $i, 'purpose' => $i, 'responsible_id' => $i, 'responsible_lost_at' => $i, 'last_issued_on' => $i, 'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            'platform_access_versions' => ['module' => $i, 'security_version' => $i, 'floor_version' => $i] + $timestamps,
            'platform_access_changes' => ['id' => $i, 'module' => $i, 'security_version' => $i, 'kind' => $i,
                'effect' => $i, 'ref' => DataClass::Personal, 'effective_at' => $i],
            // Erster Organisations-Admin (#36 T8, E54): bestätigende Stelle nur als Funktion; Link und Code nur als Hash
            'first_admin_requests' => ['id' => $i, 'organization_id' => $i, 'account_id' => $i, 'confirming_function' => $i, 'guest_access_id' => $i, 'assignment_id' => $i,
                'state' => $i, 'expires_at' => $i, 'decided_at' => $i, 'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            // Ursachen einer Kontosperre aus Zitadel (#36): nur Konto-ID und Art
            'account_locks' => ['account_id' => $i, 'cause' => $i, 'created_at' => $i],
            // Verluste einer Rolle bzw. des Rechts für den Halt (#102): ohne Konto
            'access_losses' => ['organization_id' => $i, 'module' => $i, 'target' => $i, 'lost_on' => $i],
            // Meldeaufträge an die Schule (#95, V1): Zuweisung als Bezug zu einer Person, keine Namen oder Adressen
            'access_notices' => ['id' => $i, 'organization_id' => $i, 'kind' => $i, 'assignment_id' => $i,
                'function_role' => $i, 'holders' => $i, 'reviews_open' => $i, 'created_at' => $i, 'done_at' => $i, 'dispatch_reference' => $i, 'done_by' => $i],
            // Ausgangswarteschlange (#9): Ereignisse tragen nur IDs, darunter die pseudonyme Kennung `sub`
            'outbox_events' => ['id' => $i, 'type' => $i, 'subject' => DataClass::Personal, 'payload' => DataClass::Personal] + $timestamps,
            // Zustand (#84): Zähler und Kennungen, keine Personendaten
            'ident_state' => ['id' => $i, 'state_id' => $i, 'register_entries' => $i, 'register_bytes' => $i, 'access_losses_since' => $i,
                'guard_nonce' => $i, 'register_applied_at' => $i] + $timestamps,
            'event_deliveries' => ['id' => $i, 'event_id' => $i, 'module_id' => $i, 'status' => $i, 'attempts' => $i,
                'next_attempt_at' => $i, 'last_status' => $i, 'last_error' => $i, 'delivered_at' => $i] + $timestamps,
            // Instanzen der Module (#91): kein Personenbezug; Tokens nur als Hash in service_account_tokens (eduksx/core)
            'module_instances' => ['id' => $i, 'module_id' => $i, 'service_account_id' => $i, 'name' => $i, 'base_url' => $i, 'oidc_client_id' => $i, 'return_url' => $i,
                'passkey_state' => $i, 'passkey_delivers' => $i, 'passkey_read_at' => $i, 'passkey_tried_at' => $i, 'passkey_lowered_at' => $i,
                'passkey_epoch' => $i, 'account_form' => $i, 'form_request' => $i, 'form_requested_by' => $i, 'form_requested_operator' => $i, 'form_requested_at' => $i] + $timestamps,
            // Passkey-Pflicht (#118, #130): Ausnahmen als Personendaten, nie mit Grund (PP7)
            'passkey_policies' => ['id' => $i, 'scope' => $i, 'organization_id' => $i, 'active' => $i, 'enabled_at' => $i, 'grace_days' => $i,
                'order_reference' => $i, 'operator' => $i, 'lock_version' => $i] + $timestamps,
            'passkey_exemptions' => ['account_id' => $i, 'until' => DataClass::Personal, 'organizations' => $i, 'granted_by' => $i, 'operator' => $i] + $timestamps,
            'passkey_alerts' => ['id' => $i, 'organization_id' => $i, 'instance_id' => $i, 'kind' => $i, 'state' => $i, 'created_at' => $i, 'done_at' => $i],
            'module_instance_organizations' => ['instance_id' => $i, 'organization_id' => $i, 'created_at' => $i],
        ]);
    }
}
