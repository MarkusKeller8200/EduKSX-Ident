<?php

return [
    /*
    | Modulschlüssel aus dem Modulregister (EduKSX-Architektur docs/REGISTER-MODULE.md): englisch, Kleinbuchstaben,
    | ohne Bindestrich, nie geändert. Benennt Fehlertypen, Tokens, Ereignisse und MCP-Werkzeuge (API-Standard G2).
    */
    'module' => 'ident',

    /*
    | Steckbrief GET /.well-known/eduksx-module.json (Plattform S5). Rollen und Rechte von Ident selbst folgen dem
    | Rollenkonzept aus eduksx/core (KONZEPT-ROLLEN, ab Core 0.9; #29). Einstufung nach AGENTS.md: vertraulich (#26).
    */
    'manifest' => [
        'name' => env('EDUKSX_MODULE_NAME', 'EduKSX-Ident'),
        'operation_mode' => 'central',
        'api_versions' => ['v1'],
        'scopes_offered' => ['ident:accounts.status', 'ident:access.state', 'ident:access.assignments', 'ident:access.staffing', 'ident:transitions.report', 'ident:transitions.assign', 'ident:transitions.organizations', 'ident:access.module_roles', 'ident:access.proposals'],   // Bestandsabgleich (#92), Sperrstand und Herkunft (#36), Besetzung (#102), Übertritt (#37), Rollen im Modul (#183), Vorschläge (#159)
        'scopes_required' => [],
        'roles' => [],
        'events_emitted' => [],
        'events_consumed' => [],
        'classification' => 'confidential',
        'data_license' => null,
        'urls' => [],
        'ui' => null,
    ],

    /*
    | Dienst-Tokens der Modulinstanzen (#91, Plattform S2, Bestandsabgleich BA5): Baustein Servicekonten aus eduksx/core.
    | Verwalten und Scopes vergeben darf nur die Betreiberperson im Befehl `ident:instance` (Recht `ident.operate`).
    */
    'service_accounts' => [
        'scopes' => [
            'ident:accounts.status' => 'Bestandsabgleich der Konten (POST /api/v1/accounts/status, #92)',
            'ident:access.state' => 'Sperr- und Sicherheitsversionsstand (GET /api/v1/access/state, #36)',
            'ident:access.assignments' => 'Herkunft einer Zuweisung (GET /api/v1/access/assignments/{id}, #36)',
            'ident:access.staffing' => 'Besetzung als Stufe (POST /api/v1/access/staffing, #102)',
            'ident:transitions.report' => 'Meldung zum Übertritt, nur für die Registry (PUT und GET /api/v1/transitions/{id}, #37)',
            'ident:transitions.assign' => 'Einlösecodes, Übergabe und Ende von Zuweisungen im Übertritt, nur für die Registry (/api/v1/transitions/{id}/claims und …/assignments, #37)',
            'ident:transitions.organizations' => 'Liste der wählbaren Schulgemeinden, nur für die Registry (GET /api/v1/transition-organizations, #244)',
            'ident:access.module_roles' => 'Rollen im Modul vergeben (/api/v1/access/module-roles/…, #183)',
            'ident:access.proposals' => 'Lokal geführte Rollen als Vorschläge übergeben (POST /api/v1/access/proposals, #159)',
        ],
        'scope_abilities' => ['ident:accounts.status' => ['ident.operate'], 'ident:access.state' => ['ident.operate'], 'ident:access.assignments' => ['ident.operate'], 'ident:access.staffing' => ['ident.operate'], 'ident:transitions.report' => ['ident.operate'], 'ident:transitions.assign' => ['ident.operate'], 'ident:transitions.organizations' => ['ident.operate'],
            'ident:access.module_roles' => ['ident.operate'], 'ident:access.proposals' => ['ident.operate']],
        // jeder dieser Abrufe steht schon im eigenen Protokoll von Ident (Sicherheits- bzw. Anwendungsprotokoll): im Protokoll
        // der Servicekonten darum einmal je Stunde statt einzeln (Core #446); der Sperrstand wird jede Minute abgefragt
        'technical_scopes' => ['ident:accounts.status', 'ident:access.state', 'ident:access.assignments', 'ident:access.staffing', 'ident:transitions.report', 'ident:transitions.assign', 'ident:transitions.organizations',
            'ident:access.proposals',   // gibt nie ein Recht: Das verlangt die Bestätigung im Portal; jede Übergabe steht im Sicherheitsprotokoll (#159)
            'ident:access.module_roles'],   // ändert selbst nie eine Zuweisung: Das verlangt den Passkey der Person; nur das Abholen eines Ausgangs steht nicht eigens im Protokoll, der Schritt selbst schon (#183)
        // Frist eigener Einträge in Monaten (#243); alles andere regelt der Core (ServiceAccessLog): Zugriffe 12 Monate, Verwaltung der
        // Servicekonten und Tokens wie Rollenentscheide 5 Jahre ab deren Ende
        'audit_months' => ['instance.used' => 12, 'instance.assigned' => 12, 'instance.unassigned' => 12],
        'ability' => 'ident.operate',
        'manage_all_ability' => 'ident.operate',
        'legacy_prefixes' => [],
        'legacy_scopes' => [],
        'tables' => [
            'accounts' => 'service_accounts',
            'tokens' => 'service_account_tokens',
            'audit' => 'service_account_audit',
        ],
    ],

    /*
    | Zugang ohne Konto (Core-Baustein, E54): nur für die Bestätigung des ersten Organisations-Admins (#36). Ganzer Block
    | mit den Vorgaben des Core, weil `mergeConfigFrom` nur die oberste Ebene mischt; Laufzeit auf 14 Tage begrenzt.
    */
    'guest_access' => [
        'enabled' => true,
        'hash_key' => env('EDUKSX_GUEST_ACCESS_KEY'),
        'max_days' => 14,
        'code_ttl' => 600,
        'code_attempts' => 5,
        'code_interval' => 60,
        'codes_per_day' => 10,
        'lock_after' => 10,
        'session_idle' => 1800,
        'session_max' => 3600,
        'retention_days' => 30,
        'step_ttl' => 900,
        'purposes' => [],
        'sensitive_entry' => false,             // Ident erfasst keine Angaben von Lehrpersonen ohne Konto
    ],

    /*
    | Aufrufe bei Modulen (#266, SSRF-Schutz des Core, Fetch\SafeFetch): nur HTTPS, Port 443 und öffentliche Adressen. Die
    | bisherigen Namen IDENT_MODULES_ALLOW_PRIVATE und IDENT_MODULES_PROXY gelten weiter.
    */
    'fetch' => [
        // Ausnahmen im eigenen Netz, mit Komma getrennt: «modul.intern» oder «modul.intern:8443»; gilt auch im Betrieb
        'internal_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('EDUKSX_FETCH_INTERNAL_HOSTS', ''))))),
        // nur Entwicklung: alle internen Ziele, http und andere Ports; im Betrieb ohne Wirkung
        'allow_internal' => filter_var(env('EDUKSX_FETCH_ALLOW_INTERNAL', env('IDENT_MODULES_ALLOW_PRIVATE', false)), FILTER_VALIDATE_BOOL),
        // Leer = direkt. Mit http:// oder https:// angeben; der Proxy erhält die geprüfte IP-Adresse, nicht den Namen
        'proxy' => env('EDUKSX_FETCH_PROXY') ?: env('IDENT_MODULES_PROXY') ?: null,
    ],

    /*
    | Basis der Fehlertypen (API-Standard A6). Gemeinsame Typen: {base}/{code}, modul-eigene: {base}/{module}/{code}.
    */
    'problem_base_url' => env('EDUKSX_PROBLEM_BASE_URL', 'https://docs.eduksx.ch/problems'),

    /*
    | Pfade, deren Fehler als application/problem+json kommen (Request::is-Muster).
    */
    'api_paths' => ['api/*'],

    /*
    | Bereitschaft GET /health (S5, API D6). `deletion_register` (#84) ist kritisch: Solange das Löschregister nicht
    | angewendet ist, meldet Ident 503 und der Proxy schickt keine Anfragen.
    */
    'health' => [
        'checks' => ['database', 'migrations', 'queue', 'storage', 'deletion_register'],
        'critical' => ['database', 'migrations', 'deletion_register'],
    ],

    /*
    | Abruflimit «api» je Minute (API-Standard C5): je Token, sonst je Adresse.
    */
    'rate_limit' => [
        'api' => (int) env('EDUKSX_RATE_LIMIT_API', 120),
    ],

    /*
    | Sicherheitskopfzeilen (API-Standard C6, Plattform §6). frame-src ergänzen nur, wenn das Modul etwas einbettet.
    */
    'security_headers' => [
        'frame_src' => ["'self'"],
        'hsts' => 'max-age=31536000; includeSubDomains',
    ],

    /*
    | CORS-Voreinstellung (API-Standard C6), gilt, solange das Modul keine eigene config/cors.php hat:
    | öffentliche GET-Endpunkte für alle Herkünfte, ohne Cookies. Schreibende Endpunkte: eigene config/cors.php mit
    | einer Liste von Herkünften je Instanz, nie «*» mit Anmeldedaten.
    */
    'cors' => [
        'paths' => ['api/*'],
        'allowed_methods' => ['GET', 'HEAD', 'OPTIONS'],
        'allowed_origins' => ['*'],
        'allowed_origins_patterns' => [],
        'allowed_headers' => ['Accept', 'Accept-Language', 'Authorization', 'Content-Type', 'If-None-Match', 'X-Request-Id'],
        'exposed_headers' => ['ETag', 'EduKSX-Release', 'Retry-After', 'X-Request-Id'],
        'max_age' => 86400,
        'supports_credentials' => false,
    ],

    /*
    | Sicherheitsprotokoll (Core-Baustein). `mergeConfigFrom` mischt nur die oberste Ebene: Darum steht hier der ganze
    | Block mit den Vorgaben des Core (Stand eduksx/core v0.20.0). Eigene Aktionen: Anträge zum Halt (#96, HI11) gehören
    | zur Kategorie `holds` und bleiben, solange ihr Halt läuft, danach die Frist (DB-Standard A7a Regel 8, DB-E25).
    */
    'security_log' => [
        'table' => 'security_events',
        'retention_days' => 365,
        'retention' => [
            'roles' => 1825,
            'approvals' => 1825,
            'sensitive' => 1825,
            'emergency' => 1825,
            'holds' => 365,
        ],
        'categories' => [
            'ident.hold_' => 'holds',
            'ident.module_role.' => 'sensitive',   // Entscheide 5 Jahre ab dem Eintrag (`roles` rechnete ab dem Ende des Kontos, also bis 10 Jahre); abgewiesene (`ident.module_role_refused`) 1 Jahr (#183, VM14)
            // Entscheide im Portal (#150–#152, #187) wie Rollenentscheide 5 Jahre; Anmeldung und Ansichten 1 Jahr
            'ident.portal.member' => 'roles',
            'ident.portal.assignment' => 'roles',
            'ident.portal.import' => 'roles',
            'ident.portal.proposal.confirmed' => 'roles',   // Entscheide über Vorschläge aus Modulen (#159)
            'ident.portal.proposal.rejected' => 'roles',
            'ident.portal.role' => 'roles',
            'ident.portal.config' => 'roles',
            'ident.portal.invitation.accepted' => 'roles',
            'ident.portal.invitation.declined' => 'roles',
            'ident.first_admin.invited' => 'roles',   // Betrieb im Auftrag der Schule: gleiche Frist wie deren eigene Entscheide
            'ident.first_admin.member_confirmed' => 'roles',
            'ident.operator_access.requested' => 'roles',   // wer Zugang zum Betreiberbereich hat, mit beiden Personen
            'ident.operator_access.approved' => 'roles',
            'ident.operator_access.rejected' => 'roles',
            'ident.operator_access.expired' => 'roles',
            'ident.operator_access.revoked' => 'roles',
            'ident.portal_' => 'roles',   // Freischaltung und Sperre je Schule mit Auftrag (VS16)
        ],
        'end_actions' => [],
        'max_days' => 3650,
        'denied_window_minutes' => 60,
        'allowed_window_minutes' => 60,
    ],
];
