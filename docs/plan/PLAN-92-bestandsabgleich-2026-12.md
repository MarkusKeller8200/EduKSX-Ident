<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Ident #92 – Bestandsabgleich: POST /api/v1/accounts/status

Grundlage: EduKSX-Architektur `docs/KONZEPT-BESTANDSABGLEICH.md` §4.1, BA1–BA16, Auflagen A1–A14; Schemas
`spec/v2/account-status-request.schema.json`, `spec/v2/account-status.schema.json` (PR 260). Baut auf #91 (PR 94).

**Status je Punkt:** Offen, In Arbeit, Im Test, Erledigt.

| Nr. | Punkt | Status |
| --- | --- | --- |
| Q1 | Route `POST /api/v1/accounts/status`, Middleware `throttle`-frei, dafür eigene Begrenzung (Q6), `eduksx.service-token:ident:accounts.status`, `ident.instance` (#91). Nur Dienst-Token, keine Personen. | Offen |
| Q2 | **Schalter** `IDENT_ACCOUNTS_STATUS_ENABLED` (Vorgabe aus). Aus → `503` ohne Inhalt der Anfrage. Einschalten erst, wenn das Löschregister nach einem Zurückspielen angewendet wird (#84, BA15); bis dahin bleibt der Schalter in Produktion aus. | Offen |
| Q3 | **Prüfung der Anfrage** nach dem Schema (Felder, 1–500 Paare, keine Duplikate, `subject` ohne `@`/Leerraum, UUID); `issuer` muss `ident.issuer` sein. Fehler `422` als problem+json **ohne** Feldwerte und ohne Liste der Fehler (BA11): nur «Anfrage entspricht nicht dem Schema». Validierung im Code (Schema v2 kommt erst mit eduksx/core 0.9 in Ident). | Offen |
| Q4 | **Status je Paar** in genau dieser Reihenfolge: kein Konto zu Aussteller+Subjekt → `unknown`; Organisation besteht nicht oder gehört nicht zur Instanz (BA9) → `removed`; keine **bestätigte** Zugehörigkeit → `removed`; keine Modulrolle des Moduls der Instanz → `unassigned`; sonst `active`. Konten ohne Subjekt (nie angemeldet) sind nicht abfragbar. Zwei Abfragen für alle Paare (Konten, Zugehörigkeiten mit Rollen), kein N+1. | Offen |
| Q5 | **Antwort** `issuer`, `state_id`, `generated_at` (UTC, `Z`), `accounts` in der Reihenfolge der Anfrage; `Cache-Control: no-store`. Nur Werte, die das Modul gesendet hat, plus Status. | Offen |
| Q6 | **Mengenbegrenzung je Token** (A5): je Stunde höchstens `max(10, 2 × ⌈Bestand der Instanz / 500⌉)` Aufrufe; Bestand = bestätigte Zugehörigkeiten in den Organisationen der Instanz. Darüber `429` mit `Retry-After`. | Offen |
| Q7 | **Warnung bei vielen `unknown`** (A5): Ein Aufruf mit mehr als 5 und mehr als 10 % `unknown` schreibt `ident.accounts_status.unknown_high` (Stufe warning) mit Instanz-ID und Zahlen; Schwellen in `config/ident.php`. | Offen |
| Q8 | **Protokoll** (BA11): je Aufruf eine Zeile `ident.accounts_status` mit Instanz-ID, Anzahl Paare und Anzahl je Status. Keine Subjekte, keine Organisationen, kein Inhalt. Nichts gespeichert, kein Zwischenspeicher. Ausnahmen im Endpunkt werden ohne Meldungstext protokolliert. | Offen |
| Q9 | **Stand-Kennung** `state_id` (BA15): Tabelle `ident_state` (eine Zeile, UUID), angelegt bei der Migration; Befehl `php artisan ident:deletion-register renew-state` (umgesetzt statt `ident:state renew`; Betreiberkürzel, Sicherheitsprotokoll) für «nach dem Zurückspielen»; #84 ruft denselben Schritt nach dem Anwenden des Löschregisters auf. | Offen |
| Q10 | **Steckbrief** (S5): `scopes_offered` um `ident:accounts.status` ergänzen. | Offen |
| Q11 | **Tests** nur mit erfundenen Kennungen: je Status, fremde Organisation → `removed`, Schalter aus → 503, falscher `issuer`/zu viele/doppelte Paare → 422 ohne Werte, kein Subjekt in Protokoll und Fehlern, `state_id` ändert sich nach `renew`, Begrenzung 429, Warnung, Reihenfolge, Abfragen ohne N+1. | Offen |
| Q12 | **Doku**: README (Endpunkt), BETRIEB.md (Schalter, `renew`, Proxy darf Inhalt nicht protokollieren – Vorgabe für Operation, A9), Verzeichnis (Abfrage ohne Speicherung), DSFA (Restrisiko Abfrage nach K1/A5), CHANGELOG. | Offen |

**Nicht in #92:** Lauf im Modul (Core #310), Proxy-Einstellungen (Operation #212), Löschregister anwenden (#84).

## Auflagen privacy-reviewer zum Plan (18.12.2026, «unbedenklich mit Auflagen»)

| Nr. | Auflage | Umsetzung | Status |
| --- | --- | --- | --- |
| R1 | Inhalt begrenzen (256 KB → 413), kaputtes JSON/Content-Type/falscher `issuer` = gleiche allgemeine 422; Reihenfolge Token → Scope → Instanz → 503 → 422 | Q1–Q3 | Offen |
| R2 | Modulrolle an der bestätigten Zugehörigkeit derselben Organisation; Test Rolle nur in B → A `unassigned` | Q4 | Offen |
| R3 | Fremde oder nicht bestehende Organisation immer `removed`, ohne Konto nachzuschlagen (folgt aus BA9 «anders als `removed` nur für Organisationen der Instanz») | Q4 neu: Organisation zuerst | Offen |
| R4 | Begrenzung nach Paaren je Instanz: höchstens `max(500, 2 × Bestand)` Paare je Stunde | Q6 neu | Offen |
| R5 | `unknown` zusätzlich je Instanz über 24 Stunden zählen (absolut und relativ) | Q7 | Offen |
| R6 | Auch abgewiesene Aufrufe (422, 429, 503) als Zeile mit Instanz und Code; Frist in BETRIEB.md; Test: Fehler bringt kein Subjekt ins Log | Q8 | Offen |
| R7 | Tests zu R1, R2, R4, R6 | Q11 | Offen |
| R8 | Vor dem Einschalten: selbsttätige Sperre nach dem Zurückspielen (Stand des Löschregisters gegen `ident_state`) | #84, Q2, Q9 | Offen |

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung Plan Ident #92 (Bestandsabgleich POST /api/v1/accounts/status)

Stand: 18.12.2026, `origin/main`. PR 100 gemergt 2026-12-18T13:09:22Z; Issue #92 noch **offen** (wegen Testliste).

**Einstufung: Plan** (Umsetzungsplan mit Auflagen R1–R8). Konzept steht in Architektur `KONZEPT-BESTANDSABGLEICH.md` §4.1, BA1–BA16; Schemas in `spec/v2` (PR 260). Umsetzung in Ident: README, `BETRIEB.md`, `CHANGELOG.md`.

| Nr | Punkt | Status heute | Beleg |
|---|---|---|---|
| Q1 | Route, Middleware | 🟢 Erledigt | `routes/api.php` Z. 21–22 |
| Q2 | Schalter, Vorgabe aus | 🟢 Erledigt | `config/ident.php`, `.env.example` (`IDENT_ACCOUNTS_STATUS_ENABLED=false`) |
| Q3 | Prüfung der Anfrage, 422 ohne Werte | 🟢 Erledigt | `AccountStatusController.php`, Test «one general error without values» |
| Q4 | Status je Paar, kein N+1 | 🟢 Erledigt | `AccountStatus.php`, Test «queries do not grow» |
| Q5 | Antwort, no-store | 🟢 Erledigt | `AccountStatusController.php` |
| Q6 | Mengenbegrenzung, 429 | 🟢 Erledigt | Controller Z. 103–120, Tests «calls/pairs per hour» |
| Q7 | Warnung `unknown` | 🟢 Erledigt | Controller (`unknown_high`, `unknown_high_24h`) |
| Q8 | Protokoll ohne Inhalt | 🟢 Erledigt | Controller (`ident.accounts_status`, `.rejected`) |
| Q9 | `state_id`, `renew-state` | 🟢 Erledigt | `ManageDeletionRegister.php`, Test «state_id changes after renew» |
| Q10 | Steckbrief `scopes_offered` | 🟢 Erledigt | `config/eduksx.php` Z. 18 |
| Q11 | Tests | 🟢 Erledigt | `tests/Feature/AccountStatusTest.php` (11 Tests) |
| Q12 | Doku | 🟢 Erledigt | README, `BETRIEB.md`, Verzeichnis, DSFA, `CHANGELOG.md` |
| R1 | Inhalt begrenzen 413, Reihenfolge | 🟢 Erledigt | Controller (`MAX_BYTES = 262144`) |
| R2 | Rolle an derselben Zugehörigkeit | 🟢 Erledigt | `AccountStatus.php` Z. 17 |
| R3 | Organisation zuerst | 🟢 Erledigt | `AccountStatus.php` Z. 14 |
| R4 | Paare je Stunde | 🟢 Erledigt | Controller Z. 109–110 |
| R5 | `unknown` über 24 h | 🟢 Erledigt | Controller (`unknown_min_24h`), Test |
| R6 | Abgewiesene Aufrufe protokollieren | 🟢 Erledigt | Controller (`rejected`) |
| R7 | Tests zu R1, R2, R4, R6 | 🟢 Erledigt | `AccountStatusTest.php` |
| R8 | Sperre nach Zurückspielen | 🟢 Erledigt | `RegisterGuard`, `RequireAppliedRegister`, #84 (PR 98) |

## Offen oder unklar

- Issue #92 offen (Testliste nicht vollständig abgehakt; zuletzt wieder geöffnet).
- Schalter bleibt in Produktion aus, bis Löschregister-Sicherung (Operation #214) und Proxy-Einstellung (Operation #212) stehen.
- Lauf im Modul: Core #310 (nicht Teil von #92).
