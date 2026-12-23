# Verzeichnis der Bearbeitungen – Modul `ident`

Vorlage aus EduKSX-Architektur ([Modulvorlage](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-MODULVORLAGE.md) 4.3) – kopieren als
`docs/DATENSCHUTZ-VERZEICHNIS.md` im Modul. Grundlage: DB-Standard B7–B9, API-Standard C9. Arbeitshilfe, keine
Rechtsberatung. Nur erfundene Beispiele, keine echten Personen- oder Organisationsnamen.

Stand: 2026-12-17 · Modulversion: 0.1.0 · Verantwortlich (Modul): Projektverantwortliche:r EduKSX-Ident · Geprüft durch Fachperson: **OFFEN**

## 1. Angaben zum Modul

| Feld | Inhalt |
|---|---|
| Modul (Schlüssel, Marketingname) | `ident`, EduKSX-Ident |
| Betriebsart | zentral (`operation_mode` = central) |
| Verantwortliche (Datenherrschaft) | die Schule bzw. Gemeinde als öffentliches Organ; Plattform als Auftragsbearbeiterin |
| Auftragsbearbeitungsvertrag | **OFFEN** |
| Anwendbares Recht | IDG ZH (öffentliches Organ); strengstes gilt (DB B7) |
| Höchste Datenklasse | personenbezogen (Felder); Einstufung Kanton ZH im Steckbrief: vertraulich (Schutzbedarf nach AGENTS.md) |
| Folgenabschätzung nötig? | Ja, Vorabkontrolle voraussichtlich nötig (#42); Entwurf in [DATENSCHUTZ-FOLGENABSCHAETZUNG.md](DATENSCHUTZ-FOLGENABSCHAETZUNG.md) (#68) |
| Datenort | **OFFEN** (Server noch nicht bestimmt); Vorgabe Schweiz |

## 2. Bearbeitungen

Eine Zeile je Zweck. Spalten «Tabellen» und «Operationen» werden aus dem Code erzeugt (DB B9, API C9), der Rest von
Hand gepflegt.

| Zweck | Rechtsgrundlage / Auftrag | Betroffene | Datenkategorien (Klassen) | Tabellen | Operationen (`operationId`) | Empfänger (Scopes, Module, Dritte) | Löschfrist |
|---|---|---|---|---|---|---|---|
| Anmeldung über Zitadel/Edulog: Konto anlegen, Zugehörigkeit vorschlagen | **OFFEN** | Lehrpersonen, Verwaltung (Lernende werden abgewiesen; ein Konto entsteht nur mit einem Vorschlag für eine aufgenommene Organisation, auf anderen Anmeldewegen keines, #82) | Kennung (`subject`, `edulog_tech_id`), Name, E-Mail (personenbezogen) | `accounts`, `memberships` | `mapEdulogIntent` | Zitadel (Profil, E-Mail, Metadaten) | bis zur Löschung in Zitadel; nie verknüpfte Konten nach 30 Tagen (`ident:accounts prune-unlinked`, #81) |
| Beginn einer Zuweisung im Token (#168, MX22): Wartefrist der zweiten Person im Modul | **OFFEN** | Personen mit Zuweisungen oder Plattformrollen | Tag, seit dem die Zuweisung ununterbrochen gilt, höchstens 30 Tage zurück; Zeitpunkt der letzten Entsperrung (intern) | `role_assignments`, `platform_assignments` (`resumed_at`) | `appendClaims` | eingeschaltete Module über das Token (`valid_from`) | Entsperrung 31 Tage, sonst wie die Zuweisung |
| Plattform-Claims für die Module | **OFFEN** | Lehrpersonen, Verwaltung | Organisationen und Modulrollen (intern) | `memberships`, `module_roles`, `organizations` | `appendClaims` | Module über das Token (Claims `eduksx_orgs`, `eduksx_roles`) | – |
| Zuweisungen von Funktionsrollen (#36) | **OFFEN** | Lehrpersonen, Verwaltung, weitere Mitarbeitende | Konto-ID, Funktionsrolle, Geltungsbereiche (technische IDs), Gültigkeit, Grundlage und Auftrag als Referenz, handelnde Konten, letzte Überprüfung zum Schuljahr (intern) | `role_assignments` | – (Befehl `ident:assign`) | Module über den Claim Version 2 (nur eigene Einträge, eine Organisation) | 5 Jahre nach dem Ende; bei Löschung des Kontos sofort |
| Sperr- und Versionsdienst (#36, E52) | **OFFEN** | Personen mit Zuweisungen | `sub`, Zuweisungs-ID, Wirkung, Zeitpunkt | `access_versions`, `access_changes`, `account_locks` (Ursache einer Kontosperre) | `accessState`, Ereignis `ident.access.changed` | nur das betroffene Modul (Dienst-Token der Instanz bzw. Ereignis) | aufgehobene Sperren und Entzüge nach 6 Minuten; wirksame Sperren bis zur Aufhebung |
| Zuordnung der Rollen und eigene Rollen je Schule (#36, R15, R39) | **OFFEN** | Beantragende und genehmigende Konten | Konto-ID der handelnden Konten, Auftragsreferenz, Betreiberkürzel, Zuordnung, Freigabe der Zugangsrolle mit Aufgabe der Schule (#161), Rollenschlüssel und -name (intern) | `access_configurations`, `custom_roles` | – (Befehl `ident:access-config`) | das betroffene Modul erhält nur die neue Version (`ident.access.changed`) | Versionen 5 Jahre nach Ablösung; eigene Rollen mit der Organisation; Konto-Bezug in den Tabellen bei Löschung geleert, im Sicherheitsprotokoll 1 Jahr |
| Zugangsrolle für das Konto bei der ersten Anmeldung in einem Modul (#161, RO27) | **OFFEN** (Aufgabe der Schule nennt die Freigabe) | Mitarbeitende mit einer freigegebenen Funktionsrolle; keine Lernenden oder Erziehungsberechtigten | Eintrag im Token: Modulrolle, Funktionsrolle, Geltungsbereich, Kennung und Ende der Zuweisung, Organisation (intern) | keine eigene Tabelle; Freigabe in `access_configurations` | – (Befehl `ident:access-config`) | das Modul, bei dem sich die Person anmeldet | Token höchstens 5 Minuten; Freigabe wie die Zuordnung |
| Passkey-Pflicht und Ausnahmen (#118) | **OFFEN** | alle Konten; mit Ausnahme: einzelne Mitarbeitende, Eltern, Externe | Merkmal `eduksx_passkey_required` (berechnet, nicht gespeichert); Ausnahme: Konto-ID, Ende, betroffene Organisationen, handelndes Konto, Betreiberkürzel, nie ein Grund | `passkey_policies`, `passkey_exemptions`, `passkey_alerts` | `appendClaims` (Befehl `ident:passkey`) | das Modul der Anmeldung (ID-Token) | Ausnahme bis zum Ende bzw. zur Löschung des Kontos; Meldungen 12 Monate nach Kenntnisnahme; Sicherheitsprotokoll 1 Jahr |
| Plattformrollen (#36, E41, E88) | **OFFEN** | Mitarbeitende des Plattformbetriebs, Personen mit fachlichen Plattformrollen | Konto-ID, Modul, Rolle, Stufe, Gültigkeit, Zustand, handelnde Konten, Betreiberkürzel, Auftragsreferenz (intern); im Sperrstand `sub` und Zuweisungs-ID | `platform_assignments`, `platform_access_versions`, `platform_access_changes` | `accessState`, `appendClaims` (Befehl `ident:platform`) | nur das betroffene Modul (Claim `eduksx_platform`, Dienst-Token, Ereignis) | 5 Jahre nach dem Ende; bei Löschung des Kontos sofort; Sperrstand wie oben; Sicherheitsprotokoll mit Konto-ID 1 Jahr |
| Erster Organisations-Admin (#36, E54): Bestätigung durch die Schule | **OFFEN** | vorgesehene Person, bestätigende Stelle | Konto-ID, Funktion der Stelle, Auftragsreferenz, Zustand (intern); Hash von Link und Code, Kanal, Fehlversuche; IP-Adresse zur Begrenzung (Cache, 1 Minute); auf der Seite Name, sonst E-Mail-Adresse der vorgesehenen Person | `first_admin_requests`, `guest_accesses`, `guest_access_codes`, `guest_access_sessions` | – (Seite `/bestaetigung`, Befehl `ident:first-admin`) | – | Antrag 5 Jahre nach dem Entscheid, bei Löschung des Kontos sofort; Link und Code 30 Tage nach dem Ende; Sicherheitsprotokoll mit Konto-ID 1 Jahr |
| Herkunft einer Zuweisung (#36, E53): Ein Modul zeigt, woher eine Modulrolle stammt | **OFFEN** | Personen mit Zuweisungen | `sub`, Funktionsrolle, Geltungsbereiche, Gültigkeit, Zustand, Zeitpunkt der Genehmigung (intern); Protokoll mit Instanz, Organisation, Zuweisungs-ID und Ergebnis | `role_assignments`, `account_locks`, `access_versions` | `accessAssignment` | nur das Modul mit Modulrollen aus der Zuweisung (Dienst-Token, Scope `ident:access.assignments`) | – (nicht gespeichert); Protokoll 12 Monate |
| Besetzung als Stufe (#102, KONZEPT-IDENT IA8): Module fragen, ob Personen mit dem Recht der eingeschränkten Bearbeitung bzw. für den Halt da sind | **OFFEN** | Personen mit Halt- oder Einschränkungsrecht | Antwort nur Stufe und Entzug in 30 Tagen; Entzüge ohne Konto (Organisation, Modul, Rolle bzw. Recht, Tag); Protokoll mit Instanz, Organisation und Ergebnis | `role_assignments`, `access_losses` | `accessStaffing` | das anfragende Modul (Dienst-Token, Scope `ident:access.staffing`) | Entzüge 31 Tage, Protokoll 12 Monate |
| Meldeaufträge an die Schule (#95, KONZEPT-ROLLEN HI5, HI12): Vergabe, Sperre, Entzug von Halt- und Einschränkungsrecht und Schulpräsidium, fehlende Mindestbesetzung, Überprüfung zum Schuljahr (#36) | **OFFEN** | Personen mit diesen Rollen | Art, Organisation, Zuweisungs-ID, Funktionsrolle bzw. Anzahl (Berechtigte 0 oder 1, offene Bestätigungen), Versandreferenz, Betreiberkürzel (intern) | `access_notices` | – (Befehl `ident:notice`) | Betrieb; schriftlich an das Schulpräsidium und die übrigen Berechtigten, bei der Überprüfung (E48) auch an die Verantwortung für Informationssicherheit und die Datenschutzberatung (Funktionen, keine Adressen in Ident). Die Kontaktangaben führt der Betrieb ausserhalb von Ident in den Auftragsunterlagen der Schule; Grundlage Vertrag über das Bearbeiten im Auftrag Teil E (offen) | 30 Tage nach erledigt; Zuweisungs-ID fällt mit dem Konto |
| Modulliste der angemeldeten Person (S7, #64) | **OFFEN** | Lehrpersonen, Verwaltung | Kennung `sub` aus dem Token (nur zum Nachschlagen, nicht gespeichert), Organisation, Modulschlüssel (intern) | `accounts`, `memberships`, `module_roles`, `modules` | `listMyModules` | das anfragende Modul (nur Module der Person, keine Rollen; Zwischenspeicher nur im Modul, höchstens 5 Minuten) | – (nicht gespeichert) |
| Löschung bei gelöschtem Konto in Zitadel | **OFFEN** | alle Konten | Kennung (nur als Hash im Protokoll) | `accounts`, `memberships`, `module_roles` | `receiveZitadelEvent` | – | sofort |
| Löschung nie verknüpfter Konten (#81): Anmeldung nach dem Vorschlag nie abgeschlossen | **OFFEN** | Lehrpersonen, Verwaltung | Konto mit Name, E-Mail, Edulog-Kennung, Vorschläge | `accounts`, `memberships`, `module_roles` | – (Befehl `ident:accounts prune-unlinked`, täglich) | Module nur bei schon bestätigter Zugehörigkeit (`ident.membership.removed`, `ident.role.changed`) | nach 30 Tagen (`IDENT_UNLINKED_ACCOUNT_DAYS`) |
| Löschregister (DB B3, #81, #84): Nachweis jeder Kontolöschung, verhindert das Wiederbeleben aus Sicherungen | – (keine Klartextdaten) | – | Art, Konto-UUID (pseudonym), Zeitpunkt, Grund (intern); je Zeile verschlüsselt (AES-256-GCM, eigener Schlüssel) | – (Datei ausserhalb der Datenbank, Wächterdatei `.state` daneben) | – | – | **OFFEN** (eigene Aufbewahrung, länger als die Sicherungen; eigene Sicherung nach jeder Löschung, Operation) |
| Zustand von Ident `ident_state` (#84): Zähler des Löschregisters, Wächterkennung, `state_id` für den Bestandsabgleich | – (keine Personendaten) | – | Zähler, Zufallskennungen, Zeitpunkt des letzten Anwendens | – | – | – | solange Ident betrieben wird |
| Historie der Zugehörigkeiten (#13): wer wann bestätigt, abgelehnt, Rollen geändert hat | **OFFEN** | Lehrpersonen, Verwaltung; Organisations-Admins als Handelnde | Status, Org-Rolle, Modulrollen, Zeitpunkte, Konto-IDs (intern); Name nur zur Anzeige im Befehl | `data_changes` | – (Befehl `ident:history`) | – | **OFFEN** (Aufbewahrung der Historie); Bezug auf gelöschte Konten als Handelnde wird sofort entfernt |
| Ereignisse an die Module (S4, #9, #10, #51): Änderungen an Konten, Organisationen, Zugehörigkeiten und Rollen melden | **OFFEN** | Lehrpersonen, Verwaltung | nur IDs: Konto-ID, Kennung `sub` (pseudonym; bei Zugehörigkeiten und Rollen nur, wenn das Konto verknüpft ist, #87), Organisations-ID, Org- und Modulrollen, `traceparent`; keine Namen, keine E-Mail-Adressen | `outbox_events`, `event_deliveries` | `receiveZitadelEvent`; Befehle `ident:confirm`, `ident:revoke`, `ident:roles`, `ident:organization` | Module im Modulverzeichnis, nur die abonnierten Arten (`events_consumed`), `ident.role.changed` nur an das betroffene Modul; signiert, nur HTTPS | zugestellte Ereignisse 7 Tage, übrige höchstens 30 Tage (`ident:events prune`) |
| Meldung nicht zugestellter Lösch- und Entzugsereignisse an den Betrieb (#88, Plan S3 K7) | – (kein Personenbezug in der Meldung) | – | Art, Modulschlüssel, Anzahl, Zeitpunkt; die Zeile je gescheiterter Zustellung (`ident.events.failed`) zusätzlich die pseudonyme Ereignis-ID | – (Anwendungsprotokoll) | – (Befehle `ident:events report`, `prune`) | Betrieb: VictoriaLogs und Morgenbericht (MarKusSX-Operation) | 14 Tage in VictoriaLogs (Folgenabschätzung) |
| Rechte der Dienste für Zugriffstoken (#132, Plattform S2) | **OFFEN** (je Dienst: Zweck im Eintrag, Grundlage im Auftrag) | Betreiberpersonen, handelnde Konten und die je Dienst verantwortliche Person; über den Dienst mittelbar die Personen, deren Daten das Zielmodul ausgibt | Name und Kennung des Dienstkontos, Zielmodul, Organisation, Scopes, Gültigkeit, Zustand, Referenzen, Zweck, handelnde Konten, Konto der verantwortlichen Person und Beginn des Verlusts ihres Zugangs, Betreiberkürzel, Tag der letzten Ausstellung | `service_grants`; Kennung des Dienstkontos im Sperrstand (`access_changes`, `platform_access_changes`) | `appendClaims` (Befehl `ident:service`) | Zielmodul (Claims `scope`, `eduksx_orgs`, `eduksx_roles` bzw. `eduksx_platform` im Token des Dienstes) | 5 Jahre nach dem Ende (Frist **OFFEN**); Bezug auf handelnde und verantwortliche Konten bei deren Löschung geleert; Sicherheitsprotokoll 1 Jahr |
| Feste Organisation je Anwendung (#162, KONZEPT-ANMELDUNG OA2) | **OFFEN** (Auftrag je Zuordnung) | Betreiberpersonen und handelnde Konten; bei Ablehnungen die Person, die sich anmeldet | Client-ID, Instanz, Modul, Organisation, Zustand, Zeitpunkte, Referenz, handelnde Konten, Betreiberkürzel; bei Ablehnungen Konto-ID, Client-ID, Grund (intern) | `client_bindings`; Ablehnungen im Sicherheitsprotokoll | `appendClaims` (Befehl `ident:binding`) | keine | 5 Jahre nach dem Ende (**OFFEN**, wie die Zuordnung der Rollen), danach nur Client-ID, Organisation und Zustand; Ablehnungen 1 Jahr |
| Instanzen der Module mit Dienst-Token (#91, Bestandsabgleich BA5, BA9) | – (kein Personenbezug der Instanz) | Betreiberpersonen (als Handelnde) | Instanz, Modul, zugeordnete Organisationen, Token nur als Hash; Audit mit Kürzel der Betreiberperson (pseudonym), Zeitpunkten und abgewiesenen Zugriffen | `module_instances`, `module_instance_organizations`, `service_accounts`, `service_account_tokens`, `service_account_audit` | – (Befehl `ident:instance`) | – | Instanz bis zum Entfernen; Audit 365 Tage (`ident:instance prune-audit`, Frist **OFFEN**) |
| Bestandsabgleich (#92, KONZEPT-BESTANDSABGLEICH): Module fragen den Stand der Konten ab, die sie aus Ident führen | **OFFEN** | Lehrpersonen, Verwaltung | Anfrage: Kennung `sub` (pseudonym) und Organisations-ID, nur zum Nachschlagen, weder gespeichert noch protokolliert; Antwort: dieselben Werte und ein Status | `accounts`, `memberships`, `module_roles`, `module_instance_organizations` | `POST /api/v1/accounts/status` | die anfragende Instanz, nur für ihre Organisationen (fremde Organisation immer `removed`) | – (nicht gespeichert); Protokoll nur mit Instanz und Anzahlen |
| Sicherheitsprotokoll von Ident (Core-Baustein) mit Halt durch den Betrieb (#96, KONZEPT-ROLLEN §8a HI11) | **OFFEN** | Betreiberpersonen, Konten als Ziel von Betreiberschritten | Aktion, Ziel (IDs), Ergebnis, Organisation, Betreiberkürzel (pseudonym), Zeitpunkt; Anträge zum Halt mit Geschäftsnummer und Auswahl nur, solange offen | `security_events`, `security_holds`, `security_hold_entries`, `security_hold_requests` | – (Befehle `ident:hold`, `ident:instance`, `ident:deletion-register` u. a.) | nur der Betrieb (Befehle auf dem Server); Meldung überfälliger Halte im Morgenbericht (nur IDs) | Grundfrist 365 Tage; unter Halt bis zum Ende des Halts plus 12 Monate (höchstens 5 Jahre plus 12 Monate); entschiedene Anträge 365 Tage, bestätigte solange ihr Halt läuft; offene höchstens 30 Tage |
| Modulverzeichnis (#8): angeschlossene Module mit Steckbrief und Signaturschlüsseln | – (kein Personenbezug) | – | Modulschlüssel, Adressen, Steckbrief (öffentlich), Signaturschlüssel (geheim, verschlüsselt) | `modules` | – (Befehl `ident:module`) | – | bis zum Entfernen des Moduls |
| Wiederholschutz für signierte Aufrufe aus Zitadel (#54) | – (kein Personenbezug) | – | technischer Prüfwert, Ziel, Ablaufzeit (intern) | `signed_callbacks` | `mapEdulogIntent`, `appendClaims`, `receiveZitadelEvent` | – | rund 11 Minuten, automatisch; Sicherungen können Einträge länger enthalten |

## 3. Bekanntgaben und Unterauftragnehmer

| Empfänger | Zweck | Daten | Ort | Grundlage / Vertrag |
|---|---|---|---|---|
| EduKSX-Ident | Anmeldung, Konten | Kennung, Name, E-Mail, Rollen | Schweiz | Plattform S1 |

## 4. Technische und organisatorische Massnahmen

- Mandantentrennung (DB B1), Datenklassen je Feld (DB B2), Löschregister (DB B3)
- Zugriff nur über Ident mit Rechten je Objekt; zweiter Faktor für privilegierte Rechte (API C1, C2)
- Protokolle: Änderungen (DB A7), Lesezugriffe auf «besonders schützenswert» (DB B11), Aufbewahrung …
- Sicherung und Wiederherstellung mit RPO … / RTO … (DB C2)
- Kopien für Entwicklung und Test nur anonymisiert (DB B12)
- Kontoverknüpfung: Ein gesetztes `subject` wird nie überschrieben; Konflikte werden abgewiesen, keine Dubletten (#62)
- Zustandsabfrage `/health` ohne Personendaten, nur intern bzw. für den Proxy erreichbar (#62, Operation #186)
- Verfügbarkeit: zwei Instanzen der Brücke ohne Zwischenspeicher von Rollen ([BETRIEB.md](BETRIEB.md))

## 5. Rechte der Betroffenen

| Recht | Umsetzung im Modul |
|---|---|
| Auskunft, Datenherausgabe | vorgesehen: `GET /api/v1/me/data-export` bzw. «Meine Daten» (DB B8, API C9); noch nicht gebaut (Status: Offen) |
| Berichtigung | |
| Löschung | über `ident.user.deleted` (S4) und Löschregister; nie verknüpfte Konten automatisch nach 30 Tagen (#81) |
| Einschränkung | `is_processing_restricted` (DB B13) |

## 6. Verlauf

- 2026-12-23: Freigabe der Zugangsrolle je Schule (#161) ergänzt.
- 2026-12-22: Herkunft einer Zuweisung und Überprüfung zum Schuljahreswechsel (#36, T5, T7), Zuordnung und eigene Rollen je Schule (T6), Plattformrollen und erster Organisations-Admin (T8) sowie Passkey-Pflicht (#118, #130) ergänzt.
- 2026-12-18: Besetzung als Stufe (#102) und Meldeaufträge an die Schule (#95) ergänzt.
- 2026-12-18: Massnahmen zu Kontoverknüpfung, `/health` und Verfügbarkeit ergänzt (#62).
- JJJJ-MM-TT: angelegt.
