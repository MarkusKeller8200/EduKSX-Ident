<?php

return [
    /*
    | Aussteller der Tokens (Zitadel); zusammen mit `sub` der Schlüssel eines Kontos (DB-Standard B4).
    */
    'issuer' => env('IDENT_ISSUER', 'http://localhost:8090'),

    /*
    | Startseite (#112): reine Informationsseite ohne Funktion, ohne Cookies und ohne Skripte.
    | Linkziel und -text je Umgebung (test: Testumgebung, prod: EduKSX-Homepage).
    */
    'home' => [
        'url' => env('IDENT_HOME_URL', 'https://eduksx.ch'),
        'label' => env('IDENT_HOME_LABEL', 'Zu EduKSX'),
        // Kacheln unter dem Link: «icon|Titel|Adresse», mehrere mit «;» getrennt. Icons nur aus dem freigegebenen
        // Set (EduKSX-UI): eduksx, glossary, registry. Leer = keine Kacheln.
        'tiles' => env('IDENT_HOME_TILES', ''),
    ],

    /*
    | Signaturschlüssel der Actions-v2-Ziele in Zitadel (je Ziel ein eigener Schlüssel, nie im Repository).
    */
    'signing_keys' => [
        'claims' => env('IDENT_ZITADEL_CLAIMS_KEY'),
        'intent' => env('IDENT_ZITADEL_INTENT_KEY'),
        'events' => env('IDENT_ZITADEL_EVENTS_KEY'),
    ],

    /*
    | Access-Tokens der Personen aus Zitadel (S7, #64): erwartete Zielgruppe `aud` (Projekt-ID in Zitadel), Adresse der
    | Schlüssel (Standard: <issuer>/oauth/v2/keys), Zwischenspeicher der Schlüssel in Sekunden, Toleranz der Uhren.
    */
    'api' => [
        'audience' => env('IDENT_API_AUDIENCE'),
        'jwks_url' => env('IDENT_JWKS_URL'),
        'jwks_ttl' => 3600,
        'leeway' => 30,
    ],

    /*
    | Höchstalter einer signierten Anfrage aus Zitadel in Sekunden (API-Standard B7: 5 Minuten).
    */
    'signature_max_age' => 300,

    /*
    | Edulog (KONZEPT-IDENT 2.1): Rollen mit Zugang; alle anderen (pupil, legal_guardian, other, leer) erhalten kein
    | Konto. Rollen, die eine Organisations-Admin-Rolle vorschlagen (Bestätigung nötig, I7).
    */
    'edulog' => [
        'enabled' => filter_var(env('IDENT_EDULOG_ENABLED', false), FILTER_VALIDATE_BOOL),
        'allowed_roles' => ['teacher', 'administration', 'principal', 'technician'],
        'admin_roles' => ['principal', 'administration'],
    ],

    /*
    | Modulverzeichnis (#8, Plattform S4/S5). Modulschlüssel nur aus dem Modulregister (EduKSX-Architektur
    | docs/REGISTER-MODULE.md, Stand 17.12.2026): ohne `core` (Paket, kein Dienst), `ident` (Ident selbst) und
    | `services` (reserviert). Neue Schlüssel kommen erst nach dem PR im Register hierher.
    */
    'modules' => [
        'register' => ['ops', 'glossary', 'codex', 'intranet', 'timetable', 'connect', 'licence', 'portal', 'shop',
            'sign', 'time', 'staffing', 'flow', 'planner', 'registry', 'healthcare'],
        // Pfad des Empfangs S4 im Modul (eduksx/core, eduksx.events.path), wenn kein eigenes Webhook-Ziel angegeben ist
        'webhook_path' => 'api/v1/platform-events',
        // Abruf des Steckbriefs: Zeitlimit in Sekunden und höchste Grösse in Bytes
        'timeout' => 5,
        'max_bytes' => 262144,
        // SSRF-Schutz: nur HTTPS an öffentliche Adressen. Nur in dev (lokale Module, http) einschalten.
        'allow_private' => filter_var(env('IDENT_MODULES_ALLOW_PRIVATE', false), FILTER_VALIDATE_BOOL),
        // Schlüsselwechsel: nach so vielen Tagen gilt nur noch der neue Schlüssel (#76)
        'rotation_days' => (int) env('IDENT_MODULES_ROTATION_DAYS', 7),
        // Ausgehender Proxy für Abrufe bei Modulen (#78). Leer = direkt, an die geprüfte Adresse gebunden. Mit Proxy
        // löst der Proxy den Namen auf: er muss dann selbst interne Ziele sperren.
        'proxy' => env('IDENT_MODULES_PROXY') ?: null,
    ],

    /*
    | Konten (#81, #82): Nie mit Zitadel verknüpfte Konten (Anmeldung über Edulog nicht abgeschlossen) werden nach so
    | vielen Tagen gelöscht (Entscheid 18.12.2026: 30). Löschregister (DB-Standard B3) ausserhalb der Datenbank, nur
    | anhängend; im Betrieb `/opt/eduksx/loeschregister/ident/register.jsonl` (KONZEPT-SELBSTHOSTING 4.3a).
    */
    'accounts' => [
        'unlinked_days' => (int) env('IDENT_UNLINKED_ACCOUNT_DAYS', 30),
    ],

    /*
    | Bestandsabgleich `POST /api/v1/accounts/status` (#92, KONZEPT-BESTANDSABGLEICH). Vorgabe aus; einschalten erst,
    | wenn das Löschregister verschlüsselt und getrennt gesichert ist (#84, Operation #214). Warnung bei vielen unbekannten
    | Subjekten: je Aufruf mehr als `unknown_min` und mehr als `unknown_ratio` der Paare, über 24 Stunden mehr als
    | `unknown_min_24h` und mehr als `unknown_ratio`.
    */
    'accounts_status' => [
        'enabled' => filter_var(env('IDENT_ACCOUNTS_STATUS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'unknown_min' => 5,
        'unknown_min_24h' => 50,
        'unknown_ratio' => 0.1,
    ],
    // Pflicht in Produktion; ausserhalb davon ohne Angabe storage/app/loeschregister/register.jsonl
    'deletion_register' => env('IDENT_DELETION_REGISTER') ?: null,
    // Schlüssel des Löschregisters (#84, 32 Byte, `base64:…`), getrennt von APP_KEY und vom Register abgelegt; in
    // Produktion Pflicht. Ohne Schlüssel (nur ausserhalb Produktion) schreibt Ident Klartextzeilen.
    'deletion_register_key' => env('IDENT_DELETION_REGISTER_KEY') ?: null,

    /*
    | Instanzen der Module (#91): gesperrte Servicekonten entfernter Instanzen so viele Tage aufbewahren, dann löscht sie
    | `ident:instance prune-audit` (Vorschlag 1 Jahr; Frist OFFEN). Den Audit dazu löscht der Core nach eigenen Fristen (#243).
    */
    'instances' => [
        'audit_retention_days' => (int) env('IDENT_INSTANCES_AUDIT_DAYS', 365),
    ],

    /*
    | Kürzel der Betreiberperson für ändernde Befehle (#77), sonst je Aufruf `--operator=`. Steht im Sicherheitsprotokoll.
    */
    'operator' => env('IDENT_OPERATOR'),

    /*
    | Ereignisse an die Module (#9, Plattform S4): `source` der CloudEvents = Adresse von Ident. Zustellung mit wachsendem
    | Abstand (Sekunden je Versuch: 1 Min. bis 24 Std.), danach «fehlgeschlagen». Ausgangswarteschlange begrenzt
    | aufbewahrt (Tage), denn sie trägt die pseudonyme Kennung `sub`.
    */
    'events' => [
        'source' => env('IDENT_EVENTS_SOURCE') ?: env('APP_URL', 'http://localhost'),
        'retry_delays' => [60, 300, 900, 3600, 10800, 21600, 43200, 86400],
        'timeout' => 10,
        // Aufbewahrung in Tagen: zugestellte Ereignisse, übrige (fehlgeschlagene) höchstens 30
        'delivered_retention_days' => (int) env('IDENT_EVENTS_DELIVERED_RETENTION_DAYS', 7),
        'retention_days' => (int) env('IDENT_EVENTS_RETENTION_DAYS', 30),
        // Lösch- und Entzugsereignisse: endgültig gescheiterte meldet `ident:events report` täglich dem Betrieb, nur Art,
        // Modul, Anzahl und Zeitpunkt (#88, Plan S3 K7). Ohne Zustellung löscht das Modul nie; die Daten bleiben liegen.
        'report_types' => ['ident.user.deleted', 'ident.organization.deleted', 'ident.membership.removed', 'ident.role.changed'],
        // Zitadel-Ereignisse (Actions v2, Ziel «events») → S4-Art (#10). In Zitadel genau diese Ereignisse abonnieren.
        'zitadel' => [
            'user.removed' => 'deleted',
            'user.deactivated' => 'disabled',
            'user.locked' => 'disabled',
            'user.reactivated' => 'updated',
            'user.unlocked' => 'updated',
            'user.human.profile.changed' => 'updated',
            'user.human.email.changed' => 'updated',
            'user.username.changed' => 'updated',
        ],
    ],

    /*
    | Portal (#150, KONZEPT-IDENT §3b): Verwaltung durch die Schule und den Betrieb im Browser. Vorgabe aus; ohne `enabled`
    | gibt es keine Seite unter `/portal`. `client_id`: Anwendung «Portal» beim Anbieter der Anmeldung (Aussteller ist
    | `ident.issuer`, nur https); ihr Geheimnis steht in EDUKSX_FEDERATION_PORTAL_SECRET. `operators`: Betreiberpersonen mit
    | Zugang zum Betreiberbereich als «Kürzel:Konto-ID», durch Komma getrennt; leer = niemand. Weitere vergeben
    | zwei Betreiberpersonen gemeinsam im Portal. Zeiten in Sekunden:
    | Leerlauf und Höchstdauer der Sitzung (KONZEPT-ANMELDUNG §3), Alter der Bestätigung für ändernde Schritte (VS5).
    */
    'portal' => [
        'enabled' => filter_var(env('IDENT_PORTAL_ENABLED', false), FILTER_VALIDATE_BOOL),
        'client_id' => env('IDENT_PORTAL_CLIENT_ID'),
        'operators' => env('IDENT_PORTAL_OPERATORS', ''),
        'session_idle' => 1800,
        'session_max' => 43200,
        'factor_max_age' => 600,
        // Einladungen (EL3, SL3): Gültigkeit in Tagen; Obergrenze je Organisation in 24 Stunden (darüber braucht es eine zweite Person, #192)
        'invitation_days' => 14,
        'invitations_per_day' => 50,
        // Mails (#192): Einladungen verschicken und Betroffene über ihre Zugehörigkeit informieren. Braucht MAIL_* mit SMTP über TLS und einen
        // Vertrag mit dem Mailanbieter (EL12). Ab Werk aus: Dann gibt die Schule den Link selbst weiter
        'mail' => filter_var(env('IDENT_PORTAL_MAIL', false), FILTER_VALIDATE_BOOL),
        // Nennt der Anbieter der Anmeldung die Adresse verlässlich als bestätigt (EL6)? Vorgabe nein: Dann wartet die Zugehörigkeit auf die Schule
        'trust_verified_email' => filter_var(env('IDENT_PORTAL_TRUST_VERIFIED_EMAIL', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    | Zuweisungen von Funktionsrollen (#36): beendete und abgelehnte Zuweisungen werden so viele Jahre nach dem Ende
    | gelöscht (Auflage A4, Vorgabe nach Core F38; Frist ZU PRÜFEN, A5).
    */
    'assignments' => [
        'retention_years' => (int) env('IDENT_ASSIGNMENT_RETENTION_YEARS', 5),
    ],

    /*
    | Sperrstand `GET /api/v1/access/state` (#36, IA5): höchstens so viele Abrufe je Instanz und Minute.
    */
    'access_state' => [
        'per_minute' => (int) env('IDENT_ACCESS_STATE_PER_MINUTE', 600),
    ],

    /*
    | Herkunft einer Zuweisung `GET /api/v1/access/assignments/{id}` (#36, E53): höchstens so viele Abrufe je Instanz und Minute.
    */
    'access_assignments' => [
        'per_minute' => (int) env('IDENT_ACCESS_ASSIGNMENTS_PER_MINUTE', 600),
    ],

    /*
    | Besetzung `POST /api/v1/access/staffing` (#102, IA8): höchstens so viele Abfragen je Instanz und Minute und je
    | Organisation und Stunde (über alle Module).
    */
    'access_staffing' => [
        'per_minute' => (int) env('IDENT_ACCESS_STAFFING_PER_MINUTE', 30),
        'per_org_hour' => (int) env('IDENT_ACCESS_STAFFING_PER_ORG_HOUR', 10),
    ],

    /*
    | Meldung zum Übertritt `PUT /api/v1/transitions/{id}` (#37, IA11), höchstens so viele Anfragen je Instanz und Minute. Vorgabe
    | aus: Vor dem ersten echten Übertritt beurteilt die Fachperson Datenschutz das Vorhaben (UT13); bis dahin nur erfundene Daten.
    */
    'transitions' => [
        'enabled' => filter_var(env('IDENT_TRANSITIONS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'per_minute' => (int) env('IDENT_TRANSITIONS_PER_MINUTE', 60),
        // je Instanz und 24 Stunden: übergebene Einträge, auch unbestätigte, und einzeln beendete Zuweisungen (IA13, UT16)
        'entries_per_day' => (int) env('IDENT_TRANSITIONS_ENTRIES_PER_DAY', 1000),
        'ends_per_day' => (int) env('IDENT_TRANSITIONS_ENDS_PER_DAY', 300),
        // je Instanz und 24 Stunden: Abrufe der Liste der Schulgemeinden (IA17)
        'organizations_per_day' => (int) env('IDENT_TRANSITIONS_ORGANIZATIONS_PER_DAY', 50),
    ],

    /*
    | Passkey-Pflicht (#118, #130; KONZEPT-ANMELDUNG §3d). `trial_passed`: erst auf true, wenn T1, T2 und T8 der
    | Prüfung 118 auf test bestanden sind; vorher lässt sich keine Pflicht einschalten (PM7). `per_client`: Merkmal nur an
    | Instanzen, die es verlangen (PD6); erst auf true, wenn auf test belegt ist, dass der Anmeldedienst den Client nennt.
    */
    'passkeys' => [
        'trial_passed' => filter_var(env('IDENT_PASSKEY_TRIAL_PASSED', false), FILTER_VALIDATE_BOOL),
        'per_client' => filter_var(env('IDENT_PASSKEY_PER_CLIENT', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    | Beginn einer Zuweisung im Token (`valid_from`, #168; KONZEPT-ROLLEN §8h MX22): Schlüssel der Module, durch Komma
    | getrennt. Vorgabe leer. Ein Modul erst eintragen, wenn sein Core das Feld kennt, sonst weist es das Token ab.
    */
    'valid_from_modules' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('IDENT_VALID_FROM_MODULES', ''))))),

    /*
    | Anwendungen ohne Eintrag im Modulverzeichnis (#174; KONZEPT-ANMELDUNG §4b OA10): `refuse` = kein Token. `report` meldet nur
    | und gilt allein in den Vorabversionen vor 0.4.0, für test; ab der fertigen 0.4.0 weist Ident immer ab.
    */
    'unlisted_clients' => env('IDENT_UNLISTED_CLIENTS', 'report'),

    /*
    | Lokal geführte Rollen eines Moduls als Vorschläge (#159; KONZEPT-ROLLEN §8n): Schalter für die ganze Installation, Vorgabe
    | aus. Dazu je Schule und Modul `ident:proposals enable`. Anfragen je Instanz und Minute, Einträge je Instanz und 24 Stunden.
    */
    'access_proposals' => [
        'enabled' => filter_var(env('IDENT_ACCESS_PROPOSALS', false), FILTER_VALIDATE_BOOL),
        'per_minute' => (int) env('IDENT_ACCESS_PROPOSALS_PER_MINUTE', 10),
        'entries_per_day' => (int) env('IDENT_ACCESS_PROPOSALS_ENTRIES_PER_DAY', 1000),
    ],

    /*
    | Rollen eines Moduls im Modul vergeben (#183; KONZEPT-ROLLEN §8m): Schalter für die ganze Installation, Vorgabe aus. Dazu
    | braucht es den Schlüssel `assignable_roles` im Manifest und die Freigabe der Schule. Aussetzungen je handelnde Person,
    | Modul, Schule und Tag; Abfragen je Instanz und Minute; verschiedene Personen je Instanz und Tag.
    */
    'module_roles' => [
        'enabled' => filter_var(env('IDENT_MODULE_ROLES', false), FILTER_VALIDATE_BOOL),
        // Aussetzen erst, wenn das Restrisiko über Userinfo bestätigt und auf test belegt ist (VM22 l, BETRIEB §9d)
        'suspending' => filter_var(env('IDENT_MODULE_ROLES_SUSPENDING', false), FILTER_VALIDATE_BOOL),
        'suspensions_per_day' => (int) env('IDENT_MODULE_ROLES_SUSPENSIONS_PER_DAY', 5),
        'per_minute' => (int) env('IDENT_MODULE_ROLES_PER_MINUTE', 60),
        'people_per_day' => (int) env('IDENT_MODULE_ROLES_PEOPLE_PER_DAY', 1000),
        // Anwendung der Bestätigungsseite im Anmeldedienst (PKCE, ohne Geheimnis); ohne sie gibt es keine Bestätigung
        'client_id' => env('IDENT_MODULE_ROLES_CLIENT_ID') ?: null,
    ],
    'version' => trim((string) @file_get_contents(dirname(__DIR__).'/VERSION')),
];
