# Übergabe an einen neuen Chat – EduKSX-Ident

Stand: **02.01.2027** – Version 0.4.0 (mit Portal, ab Werk aus) freigegeben am 28.12.2026, davor v0.2.0; Vorabversionen für test: 0.5.0-beta.1 (28.12.2026) und 0.5.0-beta.2 mit eduksx/core 0.19.0 (01.01.2027), noch nicht ausgerollt; dort läuft bis zum Ausrollen 0.4.0-beta.12.
[PROJEKTSTAND.md](PROJEKTSTAND.md) (aktuell), [PROJEKTSTAND-ARCHIV.md](PROJEKTSTAND-ARCHIV.md) (Verlauf), Konzepte in
`docs/KONZEPT-*.md`. Bei jeder Übergabe nachführen.

## Start nächster Chat (Übergabe 2026-12-28)

**Zuerst lesen:** CLAUDE.md → AGENTS.md → dieser Abschnitt → PROJEKTSTAND.md → passende KONZEPT-*.md.

**Stand Code und CI**
- Meilenstein «0.4.0 – Funktionsrollen (Etappe 3)» ist gebaut: Zuweisungen T1–T8 (#36), Passkey-Pflicht (#118, #130),
  Rollen-Ausnahme (#29). Letzte Vorabversion zu 0.4.0: **0.4.0-beta.12** für test (Freigabe 25.12.2026, mit der fertigen eduksx/core 0.12.0), mit #132, #144, #147, #149, #161, #162, #166, #168, #169, #170, #173, #174, #177, #180 und dem ausgeschalteten Portal (#150–#152, #186–#190); sie
  enthält auch 0.3.0. Weitere Vorabversionen und das Release nur auf ausdrückliche Freigabe.
- Im Meilenstein 0.4.0 ist kein Issue mehr offen. Die fehlenden Belege zu #174 (BETRIEB §9c) stehen in #218. Der Notzugang (KONZEPT-ANMELDUNG PP16) wird im Januar 2027 erprobt.
  Die fertige 0.4.0 erscheint ohne diese Belege (Entscheid 28.12.2026, ersetzt jenen vom 25.12.2026). **Vor dem Ausrollen von
  0.4.0 oder einer 0.5.0-beta** zuerst die Belege: Alle weisen Anwendungen ohne Eintrag immer ab. Status: Offen.
- Prüfen: `composer ci:check`. In Cloud-Sitzungen laufen Tests mit SQLite im Image `php:8.5-cli`; PostgreSQL in der CI.
- `config/eduksx.php` › `security_log` ist eine Kopie der Core-Vorgaben (Stand 0.20.0) plus `'ident.hold_' => 'holds'`
  (#96): bei jedem Update von eduksx/core mit `config/eduksx.php` des Core abgleichen. Status: 🟢 Erledigt für 0.20.0 (02.01.2027, ohne Abweichung).

**Offene Issues und ihr Status**

| Issue | Meilenstein | Status | Inhalt / Testliste |
|---|---|---|---|
| #36 | 0.4.0 | Erledigt 🟢 | Zuweisungen von Funktionsrollen; [Plan](plan/PLAN-36-zuweisungen-2026-12.md). Issue geschlossen am 25.12.2026; offene Belege in #218, nicht gebaute Teile in #159 und #160 |
| #118 | 0.4.0 | Erledigt 🟢 | Passkey-Pflicht: ab Werk aus und nicht einschaltbar; zuerst Erprobung T1–T3 und T8 mit Zitadel auf test, dann `IDENT_PASSKEY_TRIAL_PASSED`; [Plan](plan/PLAN-118-130-passkey-pflicht-2026-12.md). Issue geschlossen am 28.12.2026; offene Proben in #63 |
| #130 | 0.4.0 | Erledigt 🟢 | Stand der Passkey-Durchsetzung je Modul, mit automatischen Tests belegt. Issue geschlossen am 25.12.2026 |
| #29 | 0.4.0 | Erledigt 🟢 | Ausnahme im Konformitätstest begründet: Ident hat keine eigenen Rollen |
| #63 | 0.6.0 | Offen | Erprobung mit Entra ID, Google und Passkeys braucht test und Projektverantwortliche:n |
| #132 | 0.4.0 | Erledigt 🟢 | Zugriffstoken für Dienste mit Art und Rechten; Testliste braucht ein Zielmodul mit Core 0.11, `scopes_offered` und Rechten für Dienste; [Plan](plan/PLAN-132-dienste-zugriffstoken-2026-12.md), BETRIEB §14a. Issue geschlossen am 25.12.2026; offene Belege auf test in #218 |
| #211 | 0.4.0 | Erledigt 🟢 | Fertige Core 0.12.0 übernommen, in 0.4.0-beta.12. Beleg: auf test seit 25.12.2026, `/health` beider Instanzen und die Anmeldung aus dem Glossary gut, Issue geschlossen |
| #149 | 0.4.0 | Erledigt 🟢 | Core 0.11: Aufräumen nach Frist im Zeitplan. Beleg: Nachtläufe auf test vom 24.12.2026 ohne Fehler, Issue geschlossen |
| #180 | 0.4.0 | Erledigt 🟢 | Zugangsrolle nur mit Kennzeichnung `access_role` im Manifest (GR1), Core 0.12.0-beta.8; auf test seit 23.12.2026 mit dem Glossary. Issue geschlossen am 25.12.2026 |
| #161 | 0.4.0 | Erledigt 🟢 | Zugangsrolle (RO27): Freigabe je Schule über `ident:access-config`; auf test seit 23.12.2026 mit dem Glossary belegt. Ansicht im Portal: #150. Issue geschlossen am 25.12.2026 |
| #162 | 0.4.0 | Erledigt 🟢 | Installation fest einer Organisation zugeordnet (Teil A aus #146), [Plan](plan/PLAN-162-organisation-je-anwendung-2026-12.md), BETRIEB §9a; die Anmeldung endet bei einer Ablehnung (test, 23.12.2026). Zusatzprobe aus BETRIEB §9a in #218. Issue geschlossen am 25.12.2026 |
| #174 | 0.4.0 | Erledigt 🟢 | Anwendungen ohne Eintrag (OA10): vor 0.4.0 nur melden, ab der fertigen 0.4.0 immer abweisen. Davor auf test belegen: Anmeldung beider Konten der Verwaltung bei gefüllter Liste und der Rückweg nach KONZEPT-ANMELDUNG PP16 (BETRIEB §9c). Der Notzugang wird im Januar 2027 erprobt, nach dem Release und vor dem Ausrollen. Issue geschlossen am 28.12.2026; offene Belege in #218 |
| #173 | 0.4.0 | Erledigt 🟢 | Neue geschützte Rechte einer Plattformrolle nur mit zweiter Person (FS9). Issue geschlossen am 25.12.2026 |
| #177 | 0.4.0 | Erledigt 🟢 | Zweite Person auch bei neuen oder neu gekennzeichneten fachlichen Plattformrollen (FS9 b); Protokoll zum Vermerk `link_email` mit beiden Personen und Grund (FA8). Eine fachliche Rolle nur mit normalen Rechten gibt es nicht: Der Core verlangt für Plattformrechte mindestens `privileged` (E65). Issue geschlossen am 25.12.2026 |
| #170 | 0.4.0 | Erledigt 🟢 | Ohne Rolle kein Token, ausser «nur Anmeldung» (`ident:client`, BETRIEB §9b). Der Vermerk «Wahl entfallen» kommt mit der Wahl der Schule (#146). `link_email` mit zweiter Person (FA8). Issue geschlossen am 25.12.2026; offen nur der Vermerk, siehe #146 |
| #169 | 0.4.0 | Erledigt 🟢 | Bestandsabgleich je Konto ohne Organisation (BA17), je Instanz mit zweiter Person; Gegenstück Core #488. Issue geschlossen am 25.12.2026 |
| #168 | 0.4.0 | Erledigt 🟢 | Beginn einer Zuweisung im Token (`valid_from`, MX22), ab Werk aus; einschalten erst, wenn die Module auf einem Core mit diesem Feld laufen. Issue geschlossen am 25.12.2026; Beleg der Anmeldung auf test in #218 |
| #166 | 0.4.0 | Erledigt 🟢 | Freigegebener Stand der Rechte mit `released=1` am Sperrstand (IA10, §8k); wirkt erst mit Core #468, vor prod für jedes Modul nötig (FS11). Issue geschlossen am 25.12.2026 |
| #37 | 0.5.0 | In Arbeit | Übertritt: Teile 1 (Meldung der Registry) und 2 (Anmeldung ohne Zugehörigkeit) gemergt mit PR 210; Teil 3 (Bestätigung aus der Registry, IA13) gebaut mit PR 227, nur mit automatischen Tests geprüft; Teil 4 (einzelnes Kind, `transition_case`) gebaut, nur mit automatischen Tests geprüft, [Plan](plan/PLAN-37-uebertritt-2026-12.md), BETRIEB §14b |
| #214 | 0.5.0 | Erledigt 🟢 | Grenzen für das Schuljahr beim Eröffnen eines Übertritts (UT15), nur mit automatischen Tests geprüft. Issue geschlossen am 28.12.2026 |
| #146 | 0.7.0 | `triage` | Wahl der Schule durch die Person (Teil B, AN17); Teil A steht in #162 |
| #183 | 0.5.0 | Im Test | Rollen eines Moduls im Modul vergeben, in Ident speichern (RO30), samt Seite «Rollen im Modul» im Portal; löst PR 195 ab; ab Werk aus, nur mit automatischen Tests geprüft. Wahl W1–W25, VM22 und VM23 samt Restrisiko bestätigt am 28.12.2026; offen ist, ob auch Module ohne Schule beim Konto (heute das Glossary) vergeben dürfen (EduKSX-Architektur); Aussetzen mit eigenem Schalter bis zum Beleg auf test; [Plan](plan/PLAN-183-modulrollen-im-modul-2026-12.md), BETRIEB §9d |
| #159 | 0.5.0 | Im Test | Lokal geführte Rollen eines Moduls als Vorschläge übernehmen (UE1 bis UE13, IA12); ab Werk aus, nur mit automatischen Tests geprüft, Wahl X1–X7 bestätigt; [Plan](plan/PLAN-159-vorschlaege-2026-12.md), BETRIEB §9e. Vorgezogen aus 0.7.0 |
| #160 | 0.7.0 | `triage` | Rolle aus Edulog als Vorschlag mit Geltungsbereich (E29, Punkt aus #36, nicht gebaut) |
| #238 | 0.6.0 | `triage` | Stellvertretung bei sensibler Rolle: die vertretene Person darf nicht genehmigen (Ident kennt sie nicht) |
| #216 | 0.5.0 | Im Test | Umstieg auf eduksx/core 0.13.0: Manifest-Schlüssel `overview_roles`, `assignable_roles`; Schalter `IDENT_…` mit `off`/`no` gelten als aus. Offen: Werte auf test und prod vergleichen, ausrollen, danach Glossary und Registry melden |
| #243 | 0.5.0 | Im Test | Umstieg auf eduksx/core 0.19.0: Herkunft beendeter Zuweisungen gekürzt, Protokoll der Schule mit Zweck, Protokoll der Servicekonten nach Fristen des Core, Störungsmeldung. Lokal mit echtem Zitadel und Passkey geprüft. Offen: Testliste auf test, `EDUKSX_COMMAND_CONTACT` und Reihenfolge (BETRIEB §15a), Fristen durch die Fachperson. Danach folgen die Module |
| #250 | 0.6.0 | `triage` | Protokoll im Portal: Namen bei «Schritte des Betriebs» und Anmeldezeiten einschränken (aus der Datenschutzprüfung zu #243) |
| #244 | 0.7.0 | Im Test | Übertritt: ohne Bindung höchstens 90 Tage mit Erneuern im Portal (UT17, Fassung vom 02.01.2027, Architektur PR 537), Liste der Schulgemeinden für die Registry mit Zustimmung im Portal (IA17); Gegenstück EduKSX-Registry #1045, BETRIEB §14b |
| #245 | 0.6.0 | In Arbeit | Angriffstests (C10 Nr. 5): Test je Route und ZAP-Lauf gebaut (BETRIEB §17b). Offen: Variable `ZAP_ZIEL` setzen und ersten Lauf ansehen; der KI-gestützte Lauf wartet auf die Wahl des Anbieters |
| #246 | 0.6.0 | Im Test | Rollenübergabe aus Modulen ohne Schule beim Konto wird abgewiesen (UE5) |
| #247 | 0.6.0 | Im Test | Anmeldung mit Passkey ohne Eingabe eines Namens (GS13): angepasste Anmeldeseite in `anmeldung/` gebaut, nur lokal erprobt. Offen: auf test ausrollen (Betriebsschritte und Testliste in [`anmeldung/README.md`](../anmeldung/README.md)), echte Passkeys, Anregung an den Hersteller senden (freigegeben 02.01.2027, sendet die projektverantwortliche Person). In Texten keine Einzelheiten zum Befund |
| #253 | 0.7.0 | Im Test | Betrieb und Kontrolle der Plattform nie bei derselben Person (PP5, PP10); die Kontrollrolle bleibt bis PP12 gesperrt |
| #254, #255 | 0.7.0 | Offen | Warten auf den Vertrag mit dem Mailanbieter (#192) |
| #256 | 0.7.0 | Offen | Braucht einen Entscheid: Ident hat bewusst keinen Zugriff auf die Verwaltung des Anmeldedienstes (KONZEPT-ANMELDUNG PM4) |
| #257 | 0.8.0 | Im Test | Rolle bei einer einzelnen Einladung vormerken (EL2) |
| #258 | 0.8.0 | Offen | Wartet auf die Fachperson Datenschutz (EduKSX-Architektur #22, #228) |
| #259 | 0.8.0 | Offen | Wartet auf die Erprobung mit Microsoft und Google (#63) |
| #260 | 0.8.0 | Im Test | Zugehörigkeiten aus Einladungen enden mit dem Schuljahr, Vergleich mit einer neuen Liste (ZK9, SL4). Vor dem Ausrollen die Schulen informieren, BETRIEB §16b. Offene Teilfrage zu ZK9 (Anmeldung ohne Schulkonto) bleibt ZU PRÜFEN |
| #261 | 0.7.0 | Offen | Nur auf test mit Zugang und echten Passkeys prüfbar |
| #262 | 0.7.0 | Im Test | Seite «Passkey-Pflicht» im Portal der Schule (PD4, PD5); Ein- und Ausschalten bleibt beim Betrieb |
| #266 | 0.6.0 | Im Test | Adressen von Modulen prüft `Fetch\SafeFetch` aus eduksx/core 0.20.0, `UrlGuard` ist entfernt; BETRIEB §15b. Offen: Testliste auf test. Der Umstieg auf 0.21.0 ist nicht enthalten |
| #218 | 0.5.0 | `triage` | Offene Belege aus 0.4.0, nur auf test prüfbar (aus #36, #132, #168, #203) |
| #222 | 0.4.0 | Erledigt 🟢 | Einheitlicher Einstieg `docker/lokal.sh` für lokales Docker (README «Lokal in Docker»), am 26.12.2026 auf dem Entwicklungsrechner ausgerollt. Nur unter Linux mit Platzhalter-Images geprüft: `--nur-bauen` und fehlgeschlagener Build. Issue geschlossen am 26.12.2026 |
| #150, #151, #152 | 0.4.0 | Erledigt 🟢 | Portal für Schulen: in `main` seit 23.12.2026, ab Werk aus; [Plan](plan/PLAN-150-portal-2026-12.md), BETRIEB §16. Issues geschlossen am 28.12.2026; Erprobung mit dem echten Anmeldedienst in #191 |
| #186–#190 | 0.4.0 | Erledigt 🟢 | Rollenimport, eigene Rollen und Zuordnung, Betreiberbereich, Protokoll, Pflichtseiten: ebenso. Issues geschlossen am 28.12.2026; Erprobung mit dem echten Anmeldedienst in #191 |
| #198 | 0.4.0 | Erledigt 🟢 | Zugriffsprotokoll von Apache mit IP-Adressen ausgeschaltet; auf test belegt am 25.12.2026. Alte Zeilen laufen nach der Frist von 30 Tagen ab, letzte am 24.01.2027. Issue geschlossen am 25.12.2026 |
| #191 | 0.6.0 | `triage` | Portal auf test erproben; braucht die Anwendung «Portal» in Zitadel und zwei Konten mit Passkey |
| #192 | 0.6.0 | In Arbeit | Mails gebaut, ab Werk aus; offen sind Vertrag, Absender und Sammelversand über 50 mit zweiter Person |
| #193 | 0.7.0 | `triage` | Gemeinsamer Baustein der Rechteverwaltung; wartet auf EduKSX-Core #516 und EduKSX-UI #255 |
| #194 | 0.6.0 | `triage` | Konten beim Anmeldedienst löschen |
| #217 | 0.6.0 | `triage` | Portal: nach unvollständiger Abmeldung eine neue Anmeldung verlangen; vor dem Einschalten des Portals (#191) |
| #201 | 0.4.0 | Erledigt 🟢 | Quellcode der laufenden Version in der Fusszeile, Modulwechsel, Sitemap unter `/portal/sitemap`; offen nur der Baustein `Sitemap`, er fehlt in `@eduksx/ui` 0.13.0. Issue geschlossen am 28.12.2026; Baustein in #193, Erprobung in #191 |
| #221 | 0.6.0 | `triage` | Lokale Umgebung: Anmeldung am Portal mit echtem Windows Hello prüfen |
| #203 | 0.4.0 | Erledigt 🟢 | `GET /api/v1/me/modules` nennt auch Module aus Zuweisungen; gemeinsame Regel mit dem Portal in `App\Access\MemberModules`. Issue geschlossen am 25.12.2026; Blick auf den Modulwechsel auf test in #218 |
| #155 | 0.6.0 | `triage` | Folgenabschätzung und Verzeichnis: Teil Portal nachgeführt; Mail, Entra ID, Google und Fragen an die Fachperson offen |
| #38 | 0.9.0 | Offen | Stammdaten aus connect; die Oberfläche der Rollenverwaltung ist mit dem Portal vorgezogen |
| #103 | 0.6.0 | In Arbeit | Bei Schulen mit Portal führt allein die Zuweisung `org_admin` (Entscheid 23.12.2026); offen: alte Admin-Rollen je Schule bestätigen, Schulen ohne Portal bis zum Ende von Claim Version 1 |
| #92 | 0.4.0 | Erledigt 🟢 | Testliste abgehakt; Schalter ab Werk aus. Auf test befristete Ausnahme (BETRIEB §11), vor prod Operation #214 nötig. Issue geschlossen am 28.12.2026 |
| #112 | 0.4.0 | Erledigt 🟢 | Startseite der Brücke, auf test geprüft von der projektverantwortlichen Person. Issue geschlossen am 25.12.2026 |
| #110 | 0.6.0 | `triage` | Durch #112 abgelöst (Startseite statt 404); bleibt offen (Entscheid 28.12.2026) |
| #68 | – | geschlossen, ZU PRÜFEN | Testliste abgehakt, die Folgenabschätzung nennt die Prüfung durch die Fachperson aber weiterhin OFFEN: eines von beiden stimmt nicht |

Abgleich der Testlisten mit den automatischen Tests: [PRUEFUNG-0-4-0](pruefung/PRUEFUNG-0-4-0-testlisten-2026-12.md).

Schliessen erst nach «getestet ok» bzw. abgehakter Testliste.

**Hinweise für die Arbeit**
- Portal: Rechte nur über `App\Portal\PortalContext`, Schritte über `attempt()` im Controller, jede neue Seite in
  `PortalSitemap`. Tests mit `Tests\Support\PortalFixtures`; sie brauchen keine gebauten Dateien. Oberfläche:
  `npm run build` prüft Typen und baut.
- Tests schliessen Module mit `connectModule()` (tests/TestCase.php) an; ohne angeschlossenes Modul weist die
  Bestätigung Rollen ab (#12). TestCase ersetzt die Namensauflösung des SSRF-Schutzes.
- Ereignisse nur über `App\Outbox\IdentEvents` innerhalb der Transaktion der Änderung auslösen.
- Auf test nötig: `queue:work`, Planer (`schedule:work` oder Cron), `IDENT_EVENTS_SOURCE`, Module mit
  `ident:module add` anschliessen und den ausgegebenen Schlüssel im Modul als `EDUKSX_EVENTS_KEYS` setzen.

**Arbeitsregeln** (siehe AGENTS.md)
- Jedes Thema aus dem Chat → Issue mit Testliste; Status `_1 bereit` → `_2 in Arbeit` → `_3 Beta-Test`.
- Verbesserungen aus dem Test nur als Issue anlegen; umsetzen erst nach Freigabe.
- Releases nur nach ausdrücklicher Freigabe; `VERSION`, Tags und Releases nicht anfassen.
- Löschen nur nach Rückfrage.

## Sitzungen

### Sitzung 02.01.2027 – Modulliste antwortet auf test mit 401 (#268)

| Punkt | Status |
|---|---|
| Schlüssel von Zitadel, deren Kennung nur aus Ziffern besteht, gingen beim Einlesen verloren; behoben, mit Test | Im Test |
| Auf test einspielen und die Probe aus MarkusKeller8200/MarKusSX-Operation#484 wiederholen, erwartet 200 | Offen |

### Sitzung 02.01.2027 – Folge-Issues aus der Architektur

Auftrag: alle Issues freigeben und ausführen, die keine Dritten brauchen. Alles nur mit automatischen Tests geprüft, nichts auf test.

| Punkt | Status |
|---|---|
| Gebaut: #244, #246, #253, #257, #260, #262 und von #245 alles ausser dem KI-gestützten Lauf | Im Test |
| #247: Anmeldeseite angepasst und lokal erprobt; der Code steht öffentlich in Ident (Entscheid 02.01.2027, Kachel). Unabhängig geprüft; die danach behobenen Punkte wurden nicht nochmals unabhängig geprüft. Die CI baut und testet `anmeldung/` noch nicht | Im Test |
| Nicht gebaut, mit Grund in der Tabelle oben: #254, #255, #256, #258, #259, #261 | Offen |
| Wahl ohne Vorgabe im Konzept: Die Art «Schulgemeinde» setzt der Betrieb (#244); die Passkey-Pflicht schaltet weiterhin nur der Betrieb ein (#262); die Grenze von 5 Personen zählt über 24 Stunden (#260); alle Zugehörigkeiten aus Einladungen ohne Edulog gelten als Schulkonto (#260) | Offen |
| Zwei unabhängige Prüfungen von PR 265 (Agenten, nur gelesen): 16 Punkte. Behoben sind 13, darunter ein blockierender (letzte Admin-Person verlor den Zugang, sobald es eine zweite gab). Als Betriebsschritt in BETRIEB stehen zwei: Zuweisungen ohne Bindung von früher und die Form des Glossary. Ohne Änderung bleibt #253, von Hand nicht prüfbar, bis PP12 die Kontrollrolle freigibt | Erledigt 🟢 |
| Gilt die Befristung nach ZK9 auch für bestehende Zugehörigkeiten? Ja (Entscheid 02.01.2027, Kachel) | Erledigt 🟢 |
| Bestehende Zugehörigkeiten aus Einladungen erhalten beim ersten Lauf ein Ende: Schulen vor dem Ausrollen informieren | Offen |
| `ZAP_ZIEL` als Variable des Repositorys setzen, sonst läuft der Workflow «ZAP» nicht | Offen |

### Sitzung 28.12.2026 (nachts) – 0.5.0 für andere Module

Auftrag: alles aus 0.5.0 umsetzen, dazu möglichst alles, worauf andere Module warten.

| Punkt | Status |
|---|---|
| #216 Umstieg auf Core 0.13.0; `security_log` abgeglichen, keine Abweichung; gemergt mit PR 234 | Im Test |
| #183 Rollen im Modul, gemergt mit PR 235 (PR 195 geschlossen): Stand übernommen, Seite im Portal und Freigabe durch die Schule ergänzt; Wahl W1–W25, VM22 und VM23 bestätigt | Im Test |
| #159 Vorschläge aus Modulen und Teil 4 von #37, gemergt mit PR 237: Schnittstelle, zwei Portalseiten, Befehl `ident:proposals`; Wahl X1–X7 mit dem Merge bestätigt | Im Test |
| Unabhängige Prüfung von PR 235 und 237: nichts Blockierendes, 26 Punkte behoben, Liste in [PLAN-183](plan/PLAN-183-modulrollen-im-modul-2026-12.md) (A1–A12) und [PLAN-159](plan/PLAN-159-vorschlaege-2026-12.md) (B1–B15) | Im Test |
| Darf die zweite Person den Schritt sichten, den sie selbst bestätigt hat (VM13, PLAN-183 A10)? Ja, wie heute (Entscheid 28.12.2026) | Erledigt 🟢 |
| #218 Stellvertretung bei sensibler Rolle: automatischer Test. Ident kennt die vertretene Person nicht und schliesst sie beim Genehmigen darum nicht aus (KONZEPT-ROLLEN verlangt das, der Core kann es mit `substituteFor`): #238 | Offen |
| #214 in dieser Übergabe auf Erledigt gesetzt | Erledigt 🟢 |

### Sitzung 28.12.2026 – Versionen abschliessen und nächste planen

| Punkt | Status |
|---|---|
| Alle 12 Issues im Beta-Test auf Auftrag abgehakt, geschlossen und 0.4.0 zugewiesen (#92, #118, #150–#152, #174, #186–#190, #201). Auf test nicht belegte Punkte stehen in #63, #191, #193 und #218 | Erledigt 🟢 |
| Geschlossene Issues ohne Version (#68, #76–#78, #81, #82, #84, #87, #88, #91, #93, #96) und #206 der Version 0.4.0 zugewiesen | Erledigt 🟢 |
| Meilenstein 0.3.0 geschlossen | Erledigt 🟢 |
| Release 0.4.0 freigegeben, ohne die Belege zu #174 abzuwarten | Erledigt 🟢 |
| 0.4.0 ausrollen: erst nach den Belegen aus BETRIEB §9c (#218) | Offen |
| #110 bleibt offen und kommt in 0.6.0 | Erledigt 🟢 |
| `PortalPeopleTest` scheiterte zwischen Mitternacht in Zürich und Mitternacht UTC; nur der Test war falsch | Erledigt 🟢 |

Plan der nächsten Versionen (Vorschlag vom 28.12.2026; `triage` bleibt bis zur Freigabe):

| Version | Hauptfokus | Issues | Status |
|---|---|---|---|
| 0.5.0 | Übertritt und Rollen im Modul | #216 (zuerst), #37, #214, #183, #159, #218 | Offen |
| 0.6.0 | Portal erproben und Betriebsreife | #63, #85, #97, #99, #103, #110, #155, #165, #191, #192, #194, #217, #221, #224 | Offen |
| 0.7.0 | Zuweisungen und Passkey-Pflicht ausbauen | #135–#138, #146, #160, #182, #193 | Offen |
| 0.8.0 | Anbindung der Schulen | #141, #153, #154 | Offen |
| 0.9.0 | Externe und Stammdaten | #22, #38 | Offen |

### Sitzung 24.12.2026 (abends) – Übertritt, Teile 1 und 2 (#37)

| Punkt | Status |
|---|---|
| Meldung der Registry annehmen, Zuweisungen beenden und begrenzen, Löschfrist (UT2, UT3, UT7, UT8, UT11, IA11); ab Werk aus | Im Test |
| Anmeldung ohne Zugehörigkeit und Bestandsabgleich (UT12) | Im Test |
| Bestandsabgleich im Übertritt (BA18) und Obergrenze für das Schuljahr (UT15) im Architektur-Repository beschlossen | Erledigt 🟢 |
| Obergrenze für das Schuljahr einbauen (#214) | Im Test |
| Passkey-Pflicht für Personen ohne Zugehörigkeit (EduKSX-Architektur #440) | Offen |
| Bestätigen aus der Registry (UT5, UT6): Teil 3 gebaut am 28.12.2026 mit PR 227 (IA13, UT14, UT16; #37) | Im Test |
| Zuweisung für ein einzelnes Kind (UT7, `transition_case`, #37): die Registry muss `transition_case` in den `scope_types` ihrer Rechte melden, sonst weist die Bestätigung den Eintrag ab | Im Test |

### Sitzung 24.12.2026 – Prüfung der Verwaltung

| Punkt | Status |
|---|---|
| Portal gegen EduKSX-UI geprüft (24 Seiten, ohne Einzelseiten zu Schule, Modul und Einladung; hell am Desktop und dunkel auf dem Handy, axe-core WCAG 2.1 AA): nur der Kontrast der Wortmarke aus `@eduksx/ui` (EduKSX-UI #266) | Erledigt 🟢 |
| Abweichungen bei Fusszeile, Modulwechsel und Sitemap (#201) umgesetzt | Im Test |
| Projektstand, Übergabe, Issues #38, #92, #110, #112, #150–#152, #155, #190, #192, #193 und Meilensteine 0.6.0, 0.7.0 nachgeführt | Erledigt 🟢 |
| Meilenstein 0.3.0: alle Issues geschlossen, nie einzeln veröffentlicht; am 28.12.2026 geschlossen | Erledigt 🟢 |
| Konzept im Architektur-Repository: 15 Abweichungen des Portals (EduKSX-Architektur #412) | Offen |

### Sitzung 23.12.2026 (abends) – Portal (#150–#152, #186–#190)

| Punkt | Status |
|---|---|
| Portal gebaut, Auflagen der Datenschutzprüfung umgesetzt, gemergt mit PR 196 | Im Test |
| Zweite Runde: 14 Mängel behoben, zweite Admin-Person über die vorgesetzte Stelle (#188), Mails ab Werk aus (#192), alte Admin-Rollen (#103); Befunde B1–B13 im Plan | Im Test |
| Dritte Runde: Erste Person einer Schule ohne Edulog, Konto für Betreiberpersonen (#188), Befunde C1–C6 und D1–D7 im Plan | Im Test |
| Fragenliste: alle 15 Entscheide getroffen, siehe Plan «Entscheide» | Erledigt 🟢 |
| Aus den Entscheiden: Betreiberpersonen und Module im Portal, Link und Code von zwei Betreiberpersonen (#188) | Im Test |
| Erprobung auf test (#191) | Offen |

### Sitzung 23.12.2026 – Dienste nach KONZEPT-ROLLEN §8i (#132)

| Punkt | Status |
|---|---|
| Zweck und verantwortliche Person je Dienst, Folgen beim Ausscheiden, Ablauf im Protokoll, Sperre und Entzug im Sperrstand (DT5, DT7, DT8) | Im Test |
| Der Core wendet den Sperrstand noch nicht auf Tokens von Diensten an | Offen |
| Zitadel gibt den Scope `urn:eduksx:org:<ID>` nicht an die Brücke; entschieden (OA2, OA3): feste Zuordnung je Anwendung oder Wahl der Person in Ident, Umsetzung mit #162 (im Test) und #146 (`triage`) | Offen |
| 0.4.0-beta.1 (22.12.2026) und 0.4.0-beta.2 (23.12.2026) auf test ausgerollt, 0.4.0-beta.3 (23.12.2026) ebenso; Anmeldung aus dem Glossary prüft der Glossary-Thread mit der nächsten Beta | Im Test |
| Tabelle `settings` für den Zeitplan des Core (#147), auf test belegt | Erledigt 🟢 |
| Ausrollen auf test: nach `test-freigeben` den Ablauf `stacks-ausrollen` in MarKusSX-Operation mit `eduksx-test/ident` starten, Komodo übernimmt das Image nicht von selbst | Hinweis |
| Planer (#144): Meldungen geplanter Befehle stehen im Protokoll des Containers. Die geplanten Läufe des Core gelingen seit Core 0.11 (#149, 0.4.0-beta.3), belegt mit den Nachtläufen auf test vom 24.12.2026 | Erledigt 🟢 |

### Sitzung 22.12.2026 (Nacht) – Zugriffstoken für Dienste (#132)

| Punkt | Status |
|---|---|
| `ident:service`, Claims `scope` und Art `service`, Auflagen eingearbeitet; seit 0.4.0-beta.2 auf test | Im Test |
| Gemeldet: Glossary und Registry nennen noch keine `scopes_offered`; Core prüft nicht, ob die Organisation zur Instanz gehört; Form der Claims in `spec/v2` (diese erledigt) | Offen |

### Sitzung 22.12.2026 (Abend) – Zuweisungen abgeschlossen, Passkey-Pflicht (#36, #118, #130, #29)

| Punkt | Status |
|---|---|
| #36 T5 bis T8: Herkunft, Zuordnung je Schule, Überprüfung zum Schuljahr, Plattformrollen, erster Organisations-Admin (PR 131, 133, 134) | Im Test |
| #118, #130: Merkmal, Ausnahmen, Stand je Instanz; jede Wahl steht im Plan | Im Test |
| #29: Ausnahme statt Standardrollen (RO1 ist abgelöst) | Im Test |
| Abweichungen vom Konzept (Befehle ohne frischen zweiten Faktor, fehlende Betriebsrolle, neue Rechte innerhalb einer Modulrolle) stehen in den Plänen und sind für das Architektur-Repository gemeldet | Offen |
| Merkmal nicht einschalten, bevor Core 0.12 im Modul läuft und die Erprobung bestanden ist | Offen |

### Sitzung 22.12.2026 – Abklärung Passkeys mit Zitadel und Schulkonten (#118)

Bericht: [pruefung/PRUEFUNG-118-passkeys-zitadel-schulkonten-2026-12.md](pruefung/PRUEFUNG-118-passkeys-zitadel-schulkonten-2026-12.md).

| Punkt | Status |
|---|---|
| PP-O4: Zitadel kann die Anmeldung ohne Passkey nicht je Organisation oder Personengruppe sperren; Beleg über `amr` (`user`, `mfa`), `acr` bleibt leer | Erledigt |
| Weg zum Durchsetzen: Entscheid 22.12.2026 (Kachel) für A, der Core prüft `amr`, Ident liefert das Merkmal «unter der Pflicht»; Nachtrag PP8 in Architektur #307 | Erledigt |
| PL-O5: Schulkonten Apple, Google, Microsoft nach Dokumentation | Im Test |
| Erprobung T1–T8 auf test, im Entra-Testmandanten und am Schulgerät; T8 (Passkey-Einrichtung nach Anmeldung nur mit Passwort) vor der Umsetzung von Weg A | Offen |
| Umsetzung #118 Punkte 2–4 (Plan, `privacy-reviewer`) | Offen, erst nach dem Entscheid |

### Sitzung 22.12.2026 – Basis-Images und Blueprint-Abweichungen (#119, #60)

| Punkt | Status |
|---|---|
| #119: `FROM`-Zeilen mit Digest, Composer und Node als eigene Stufen (Dependabot liest kein `COPY --from=<Image>`) | Erledigt |
| #119: Dependabot «docker», ohne neue PHP-Minor-/Major- und Node-Major-Stände (sonst kämen keine Updates für 8.5) | Erledigt |
| #119: neues Image (`main-626a354`) läuft auf test, Image-Scan vom 22.12.2026, 17:27 hat es ohne Fehler erfasst | Erledigt |
| #60: CodeQL-Workflow, Ausnahme Sitemap | Erledigt |
| eduksx/core 0.10 mit Migration `2026_12_19_000100` (Sicherheitsprotokoll); auf test ausgeführt, `/health` überall «ok» | Erledigt |
| #60: Core-Updates über Dependabot statt Renovate (Entscheid Projektverantwortliche:r); keine App nötig (PR 123; erster Vorschlag kam sofort) | Erledigt |

- `codeql-erweitert.yml` war «offen», weil Dependabot darin eine Action angehoben hatte: Das Blueprint-Update hält die
  Datei dann für angepasst. Kommt so ein Dependabot-PR erneut, kann die Meldung wiederkehren.

### Sitzung 18.12.2026 (21:00–) – Halt-Recht und Besetzung (#95, #102)

- Vertrag `POST /api/v1/access/staffing` mit dem Core-Thread (Core #320, #339) abgestimmt: Architektur PR 276 (IA8,
  Abweichung HI2/HI6). Ident PR 107 (Entwurf): Endpunkt, `access_losses`, Meldeaufträge `access_notices`,
  `ident:notice`, `--confirmation` bei `ident:assign approve`. Meldeweg nach Kachel K1 (Empfehlung V1: Betrieb meldet
  schriftlich). Auflagen privacy-reviewer C1–C11 im Plan (Projektdateien `ident-95-102/`).
- Merge erst nach Architektur PR 276; Core erhält den Client (Core #320, #339).

### Sitzung 18.12.2026 (14:40–) – Etappe 3 Teil T1–T4 (#36)

- Kachel Markus: erster PR mit T1–T4, T5–T8 folgen je als eigener PR unter #36. Kachel: Manifest der Rechte als
  Abschnitt `access` im Steckbrief (Architektur PR 268 IA7, Core #344).
- Gebaut gegen eduksx/core `dev-main as 0.9.0`, seit dem Release v0.9.0 auf `^0.9` umgestellt.
- Lokal ansehen: `docker compose up -d --build --wait` (README «Lokal in Docker»), ohne Entwicklungswerkzeuge und Tests.
- Lokal testen: `composer install` scheitert an phpstan (nur dist); Abhängigkeiten ohne larastan in einem Hilfsordner
  installieren (`COMPOSER_PREFER_SOURCE=1 composer remove --dev larastan/larastan`), `vendor/` herüberholen, Tests mit
  Docker `php:8.5-cli`. PHPStan nur in der CI.
- reviewer und privacy-reviewer eingearbeitet: Teilstand über 10 000 Einträge, B1–B4, letzter Admin auch gesperrt und
  unter Sperre, Genehmigung prüft das Konto erneut, Kontosperre nach Ursache (`account_locks`), Anträge verfallen nach
  90 Tagen, abgeschaltetes Modul ohne Rollen. Offen B5 (mit der Frist der Rechtevergabe) und #103 (Admin ↔ `org_admin`).
- Offen: Prüfung auf test, ob Zitadel die Scopes an `preaccesstoken` gibt (BETRIEB §13).

### Sitzung 18.12.2026 (01:30–) – Brücke ausfallsicher (#62, Variante V1)

- Grundlage EduKSX-Architektur PR 220 (gemergt): zwei Instanzen ohne Zwischenspeicher. Umgesetzt B2, B4, B5, B6 (Doku),
  B8 (privacy-reviewer: unbedenklich mit Auflagen); Stand und Auflagen in [BETRIEB.md](BETRIEB.md).
- Verhaltensänderung: ein gesetztes, anderes `subject` wird nicht mehr überschrieben (`409 account_link_conflict`).
- Offen: B1/B3/B7 und Prüfung auf test (Operation #186); Meldung bei Totalausfall im Modul (eduksx/core).

### Sitzung 17.12.2026 (00:15–) – Issues bewerten, Meilensteine, Release 0.1.0

- Alle offenen Issues bewertet; neue Meilensteine 0.2.0 Core-Umstieg, 0.3.0 Ereignisse, 0.4.0 Funktionsrollen,
  0.5.0 Externe/Übertritt, 0.6.0 Rollenverwaltung. Release 0.1.0 gemergt (#52).
- Entscheide Markus 17.12.2026: erst Core nachziehen, dann weiter; Rollenkonzept kommt aus Core (#29 → 0.4.0);
  #22 auf den Ident-Teil beschränkt (Baustein in Core #149); alle 0.2.0-Issues freigegeben. Reihenfolge im Core:
  EduKSX-Core #159.
- Ohne Core-Abhängigkeit umgesetzt: #31, #25 (Code-Teil), #27 (PR #53, gemergt).
- Core 0.8 übernommen (#24, #30, #28, #26, PHPStan aus #25): Markus 17.12.2026 «Core verwenden, Rollenkonzept kommt
  erst in 0.9.0». Abdeckung 84 %, PHPStan Stufe 8 ohne Fehler. Neu #55: Warnung file_get_contents in «Tests mit
  PostgreSQL» (schon vorher auf main).
- Lokal nur PHP 8.3: Tests laufen nur in der CI (PHP 8.5).

### Sitzung 16.12.2026 (23:30–) – Blueprint 0.12.0 und Icon

- Blueprint von 0.1.0 auf 0.12.0 aktualisiert (`apply.py --aktualisieren --nur-dateien`), Issue #39, PR auf
  `claude/project-thread-wx90bh`. Konflikt `codeql-erweitert.yml` (nur Dependabot-SHA) aufgelöst: Blueprint-Stand mit
  codeql-action v4.39.5.
- Neue Werte in `blueprint.toml` gesetzt (aus AGENTS.md und README abgeleitet, **zu bestätigen**): Topics
  eduksx/zitadel/laravel/schule/identity, Webseite `auto`, Datenschutz Personendaten/vertraulich/IDG ZH/öffentliches
  Organ, Umgebungen test/produktion, Renovate `eduksx/core`, Marke `eduksx`.
- PR #40 gemergt. Secret `BLUEPRINT_ADMIN_TOKEN` eingetragen, Workflow «Einstellungen anwenden» gelaufen (13 erledigt,
  0 Fehler: Rulesets, Topics, Actions-Richtlinie, Umgebungen test/produktion, Dependabot). Von Hand im Browser:
  Release immutability, Push-Limit 5, Code review limits, Startseite (Releases, Deployments). Issue #42 (DSFA) angelegt.
- **Achtung:** Token `BLUEPRINT_ADMIN_TOKEN` läuft am 23.12.2026 ab – erneuern und Secret in allen Projekten nachführen.
- Offen (die Renovate-App ist seit 22.12.2026 nicht mehr nötig): Variablen APP_URL/DEPLOY_* sobald Server bekannt.
  PR #14 (Repo-Name in Links) ist durch #40 abgedeckt.
- Optional: Schritt `ci_plan.py nur-doku` in `tests.yml` (Blueprint #157), damit reine Doku-PRs die Tests überspringen.

### Sitzung 13.11.2026 (23:10–23:30) – Start

- Blueprint angewendet (AGPL-3.0, öffentlich, Workflow `tests`), Issues #2–#6 im Meilenstein «0.1.0 – Brücke».
- Brücke aus den PoC-Stubs als Laravel-App umgesetzt; End-to-End gegen PoC-Zitadel geprüft (Edulog-Vorschlag →
  Bestätigung → Rollen im Token; Schülerin abgewiesen).
- Werkzeuge zum PoC: EduKSX-Architektur `poc/ident-zitadel/` (Zitadel, Login V2, Edulog-Ersatz).


Neueste oben. Je Sitzung: Datum und Zeit, Thema, umgesetzte Issues, Entscheide (mit Datum), Offenes. Ältere Sitzungen
gelegentlich gekürzt nach `PROJEKTSTAND-ARCHIV.md` verschieben.

### Sitzung JJJJ-MM-TT (hh:mm–) – Thema

- …

## Entscheide

Beschlüsse mit Datum, damit sie nicht erneut diskutiert werden («Entscheid JJJJ-MM-TT: …»). Dauerhafte Regeln
gehören zusätzlich in AGENTS.md.
