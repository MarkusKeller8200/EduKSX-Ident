<?php

return [
    /*
    | Aussteller der Tokens (Zitadel); zusammen mit `sub` der Schlüssel eines Kontos (DB-Standard B4).
    */
    'issuer' => env('IDENT_ISSUER', 'http://localhost:8090'),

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
        'enabled' => (bool) env('IDENT_EDULOG_ENABLED', false),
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
        'allow_private' => (bool) env('IDENT_MODULES_ALLOW_PRIVATE', false),
    ],
];
