<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Ident #91 – Dienst-Tokens je Instanz, Zuordnung Instanz zu Organisation

Grundlage: EduKSX-Architektur `docs/KONZEPT-BESTANDSABGLEICH.md` (BA5, BA9, Auflagen A4, A5), KONZEPT-PLATTFORM S2
(modul-eigene Dienst-Tokens, Umsetzung in eduksx/core), Rollenkonzept Core E52 (Sperrstand). Stand 18.12.2026.

**Status je Punkt:** Offen, In Arbeit, Im Test, Erledigt.

| Nr. | Punkt | Status |
| --- | --- | --- |
| P1 | **Baustein aus eduksx/core 0.8 wiederverwenden** (`EduKSX\Core\Service\ServiceAccounts`, Tabellen `service_accounts`, `service_account_tokens`, `service_account_audit` als veröffentlichte Migration): Token `ident_sa_` + 40 Zeichen, nur SHA-256-Hash gespeichert, höchstens 365 Tage, einzeln widerrufbar, Konto sperrbar, abgewiesene Zugriffe mit bekanntem Token im Audit. Kein eigener Token-Code in Ident. | Offen |
| P2 | **Instanz = ein Servicekonto.** Neue Tabelle `module_instances` (UUID, `module_id` → `modules`, `service_account_id` → `service_accounts` eindeutig, `name` technisch z. B. `core-ksx`, Zeitstempel). Kein Personenbezug. | Offen |
| P3 | **Zuordnung Instanz zu Organisation:** Tabelle `module_instance_organizations` (`instance_id`, `organization_id`, eindeutig, Löschen der Organisation oder Instanz löscht die Zuordnung). Eine Instanz kann mehrere Organisationen bedienen (Schulgemeinde), eine Organisation mehrere Instanzen verschiedener Module. | Offen |
| P4 | **Scopes** (`eduksx.service_accounts.scopes`): `ident:accounts.status` (Bestandsabgleich, #92), `ident:access.state` (Sperrstand E52, später). Vergeben nur über den Betreiberbefehl; `scope_abilities` an das Recht `ident.operate` gebunden, das nur die Betreiberperson im Befehl hat. | Offen |
| P5 | **Betreiberbefehl** `php artisan ident:instance` mit `add <modul> <name> --scope=… --organization=…`, `list`, `show <instanz>`, `assign|unassign <instanz> <organisation>`, `token <instanz> --days=90` (Klartext einmal angezeigt), `revoke-token <token-id>`, `disable|enable <instanz>`. Kürzel der Betreiberperson Pflicht (#77), jeder Schritt im Sicherheitsprotokoll (`security_events`, nur IDs und Modulschlüssel) und im Audit der Servicekonten. Akteur im Core-Baustein ist ein technisches Objekt «Betreiber <Kürzel>», kein Konto. | Offen |
| P6 | **Wechsel mit Überlappung:** neues Token ausstellen, Modul umstellen, altes widerrufen (mehrere gültige Tokens je Instanz). Vorgabe 90 Tage, höchstens 365. | Offen |
| P7 | **Middleware** `ident.instance:<scope>`: prüft das Token über `ServiceAccounts::authenticate` (401/403 als problem+json, `Cache-Control: no-store`), lädt die Instanz zum Servicekonto, weist ab, wenn keine Instanz dazu gehört, das Modul inaktiv ist oder die Instanz gesperrt ist. Modul, Instanz und Organisationen stehen danach am Request; **nie aus Parametern der Anfrage** (D4). | Offen |
| P8 | **Sichtbarkeit:** `InstanceContext::organizationIds()` liefert nur die zugeordneten Organisationen; #92 und der Sperrstand nutzen nur diese Liste (BA9). | Offen |
| P9 | **Protokoll:** Middleware schreibt keine Inhalte der Anfrage; Fehlerantworten nennen weder Token noch Instanz-Interna. Zuletzt genutzt höchstens minütlich (Core). | Offen |
| P10 | **Tests:** ohne Token 401, gesperrtes/abgelaufenes/widerrufenes Token 401, fehlender Scope 403, Token einer gesperrten Instanz 401, zwei Tokens gleichzeitig gültig (Wechsel), Organisationen nur der eigenen Instanz, Löschen einer Organisation entfernt die Zuordnung. Nur erfundene Werte. | Offen |
| P11 | **Doku:** README, BETRIEB.md (Token ausstellen, wechseln, sperren), Verzeichnis der Bearbeitungstätigkeiten (Servicekonten ohne Personenbezug; Audit), CHANGELOG. | Offen |

**Nicht in #91:** der Endpunkt selbst (#92), Sperrstand E52, JWT-Zugriff über Zitadel (S2-Zusatz), Oberfläche.

**Offene Frage an den Datenschutz:** Ist der technische Akteur «Betreiber <Kürzel>» im Audit der Servicekonten
ausreichend nachvollziehbar (Kürzel = Personendatum der Betreiberperson, wie schon im Sicherheitsprotokoll #77)?

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung Plan Ident #91 (Dienst-Tokens je Instanz)

Stand: 18.12.2026, `origin/main`. Issue #91 geschlossen; PR 94 gemergt 2026-12-18T12:41:35Z.

**Einstufung: Plan** (Umsetzungsplan, Grundlage Architektur `KONZEPT-BESTANDSABGLEICH.md` BA5/BA9, KONZEPT-PLATTFORM S2). Konzeptinhalt steht schon in Architektur; die Umsetzung in `docs/BETRIEB.md` §9 und `CHANGELOG.md`.

| Nr | Punkt | Status heute | Beleg |
|---|---|---|---|
| P1 | Core-Baustein `ServiceAccounts` | 🟢 Erledigt | `ModuleInstances.php`, Migration `2026_12_18_140000_create_service_account_tables.php` |
| P2 | Instanz = Servicekonto, `module_instances` | 🟢 Erledigt | Migration `2026_12_18_140100_module_instances.php`, `Models/ModuleInstance.php` |
| P3 | Zuordnung Instanz–Organisation | 🟢 Erledigt | Tabelle `module_instance_organizations` |
| P4 | Scopes, `ident.operate` | 🟢 Erledigt | `config/eduksx.php` (`ident:accounts.status`, `scope_abilities`), `AppServiceProvider` (Gate); `ident:access.state` folgt mit #36 (PR 104) |
| P5 | Betreiberbefehl `ident:instance` | 🟢 Erledigt | `ManageInstances.php`, `OperatorActor.php` |
| P6 | Wechsel mit Überlappung | 🟢 Erledigt | `ModuleInstancesTest::test_rotation_with_overlap`, Vorgabe 90/max. 365 Tage |
| P7 | Middleware `ident.instance` | 🟢 Erledigt | `AuthenticateInstance.php`, `bootstrap/app.php` |
| P8 | `organizationIds()` | 🟢 Erledigt | `AccountStatus.php` nutzt nur diese Liste |
| P9 | Protokoll, no-store | 🟢 Erledigt | `AuthenticateInstance.php` (`Cache-Control: no-store`); «zuletzt genutzt» liegt im Core-Baustein |
| P10 | Tests | 🟢 Erledigt | `tests/Feature/ModuleInstancesTest.php` (10 Tests) |
| P11 | Doku | 🟢 Erledigt | `BETRIEB.md` §9, `DATENSCHUTZ-VERZEICHNIS.md`, README, `CHANGELOG.md` |

## Offen oder unklar

- Offene Frage an den Datenschutz (Kürzel als Akteur im Audit): im Repo nicht ausdrücklich beantwortet; Umsetzung folgt dem Auflagenstand («Auflage Datenschutz 1» im Code), ein Urteil ist nicht belegt.
- Alle Punkte auf main nachweisbar; «Auf test geprüft» laut `BETRIEB.md` teils «Im Test» (Betrieb), nicht Code.
