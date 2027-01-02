# Changelog – EduKSX-Ident

Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/), Versionen nach
[Semantic Versioning](https://semver.org/lang/de/) (MAJOR.MINOR.PATCH). Neue Einträge kommen laufend unter
**Unveröffentlicht**; `python3 .github/blueprint/release.py set X.Y.Z --commit` macht daraus eine Version.

## [Unveröffentlicht]

### Neu
- **Anmeldung mit Passkey ohne Eingabe eines Namens (#247, KONZEPT-IDENT GS3, GS12, GS13):** Neuer Ordner `anmeldung/` mit der Anmeldeseite
  des Anmeldedienstes (Login V2), angepasst für EduKSX, mit eigenem Image. «Mit Passkey anmelden» braucht keinen Namen, auch für Lernende; die
  Gestaltung ist immer jene der Plattform. Der Anmeldedienst selbst bleibt unverändert. Nur lokal mit erfundenen Konten erprobt, auf test noch
  nicht im Einsatz; ohne das neue Image ändert sich nichts. Bauen, Einstellungen und Betrieb: `anmeldung/README.md`.
- **Austritte erkennen (#260, KONZEPT-IDENT ZK9, SL4):** Zugehörigkeiten aus Einladungen ohne Edulog enden mit dem Schuljahr (31. Juli), ausser
  die Schule bestätigt sie ab dem 1. Juni in der «Überprüfung». **Gilt auch für bestehende:** Der erste Lauf befristet sie. Die letzte
  Admin-Person bleibt und wird gemeldet; gibt es später eine andere, bleiben 30 Tage für die Bestätigung. Unter «Austritte» vergleicht die Schule eine neue Liste mit ihren Personen; entzogen wird nur
  nach Bestätigung, bei mehr als 5 Personen in 24 Stunden mit zweiter Person. Die Liste wird nicht gespeichert. Neuer Befehl
  `ident:membership-terms`, alle fünf Minuten. Migration `2027_01_02_000300`: neue leere Spalten an `memberships` und `accounts`,
  Tabelle `membership_removals`.
- **Rolle bei der Einladung vormerken (#257, KONZEPT-IDENT EL2):** Bei einer einzelnen Einladung lässt sich eine Rolle mitgeben, die weder
  privilegiert noch sensibel ist und keine zweite Person verlangt. Sie gilt erst nach der Annahme und der bestätigten Zugehörigkeit und
  verfällt mit der Einladung. Migration `2027_01_02_000200`: neue leere Spalte an `invitations`.
- **Übertritt ohne Bindung an die abgebende Schule höchstens 90 Tage (#244, KONZEPT-IDENT UT17):** Führt Ident die abgebende Schule nicht,
  endet eine Rolle im Übertritt 90 Tage nach der Bestätigung, auch wenn ein späteres Ende gewählt war. Die Schule erneuert sie je Person
  in der «Überprüfung», nach Rückfrage bei der abgebenden Schule, mit denselben Prüfungen wie bei der Bestätigung und mit
  Prüfkennzeichen. Die Person erfährt das neue Ende. Migration `2027_01_02_000000`: neue leere Spalte an
  `role_assignments`. Bestehende Zuweisungen bleiben unverändert.
- **Liste der Schulgemeinden für die Registry (#244, KONZEPT-IDENT IA17):** Neuer Pfad `GET /api/v1/transition-organizations`, Scope
  `ident:transitions.organizations`: nur Name und Kennung der Schulgemeinden, die zugestimmt haben. Eine Admin-Person erteilt und widerruft
  die Zustimmung im Portal unter «Liste für den Übertritt», ab Werk aus. Die Art «Schulgemeinde» setzt der Betrieb. Migration
  `2027_01_02_000100`: zwei neue leere Spalten an `organizations`.
- **Passkey-Pflicht im Portal (#262, KONZEPT-ANMELDUNG PD4, PD5):** Die Schule sieht je Modul, ob es die Pflicht durchsetzt, und liest den Stand
  mit Admin-Recht neu. Ein- und Ausschalten bleibt beim Betrieb, mit der Bestätigung nach PD5. Die Seite nennt keine Personen.
- **Trennung von Betrieb und Kontrolle der Plattform (#253, KONZEPT-ROLLEN PP5, PP10):** Wer eine Betriebsrolle hat oder in den letzten 12
  Monaten hatte, erhält die Rolle «Informationssicherheit der Plattform» nicht, und umgekehrt, über alle Module. Die Abweisung steht mit
  dem Grund im Protokoll. Die Rolle selbst bleibt bis zur Klärung (PP12) gesperrt.
- **Angriffstests (#245, KONZEPT-API-GUIDELINE C10 Nr. 5):** Ein Test prüft jede Route ohne Anmeldung, mit fremder Kennung und mit zu tiefer
  Rolle; eine neue Route ohne Eintrag lässt ihn scheitern. Dazu der Workflow «ZAP»: passiv jede Woche, aktiv nur von Hand, nur gegen
  test. Öffentlich steht nur das Ergebnis. Er läuft erst mit der Variable `ZAP_ZIEL` (BETRIEB §17b). Die nie benutzte Auslieferung von
  Dateien unter `/storage` ist aus.
- **Übertritt, erster Teil (#37, Architektur KONZEPT-IDENT §3d):** Die Registry meldet Eröffnen, geänderten Stand und Abschluss
  über `PUT /api/v1/transitions/{id}`. Der Abschluss beendet sofort alle Zuweisungen des Übertritts, eine weggefallene Klasse
  oder Schulgemeinde die ihren. Rollen im Übertritt gibt es nur noch zu einem gemeldeten, offenen Übertritt und längstens bis
  zum 31. Juli vor der Aufnahme. Ab Werk aus (`IDENT_TRANSITIONS_ENABLED`, BETRIEB §14b). Migration `2026_12_25_000000`: neue
  Tabelle `transitions`.
- **Übertritt, zweiter Teil (#37, KONZEPT-IDENT UT12):** Eine befristete Rolle im Übertritt genügt für die Anmeldung an der
  Registry der aufnehmenden Schule, ohne Zugehörigkeit. Das Token trägt nur diese Rollen und nur diese Schule; in anderen Modulen
  gelten Rollen im Übertritt nie. Verlässt die Person die abgebende Schule in Ident, endet die Rolle sofort. Im Bestandsabgleich
  ist das Konto bis dahin `active`. Portal: eigene Liste in der Überprüfung und Abschnitt «Übertritt» im eigenen Bereich.
  `ident:assign request` mit `--sending-org=<ID>|none`. Migration `2026_12_25_010000`: neue leere Spalte an `role_assignments`.
- **Übertritt, Grenzen für das Schuljahr (#214, KONZEPT-IDENT UT15):** Eröffnen lässt sich ein Übertritt nur für ein Schuljahr, das
  höchstens zwei Jahre voraus liegt und dessen 31. Juli noch nicht vorbei ist, sonst 422 `school_year_out_of_range`. Bestehende
  Übertritte lassen sich auch später noch ändern und abschliessen.
- **Übertritt, dritter Teil (#37, KONZEPT-IDENT UT14, UT16, IA13):** Die Registry übergibt ihre Auswahl an Rollen; gültig wird sie erst,
  wenn die Rechteverwaltung der aufnehmenden Schule sie im Portal mit frischem Passkey bestätigt. Personen anderer Schulen lösen
  dafür zuerst einen Link mit ihrem eigenen Konto ein und können ihn wieder zurückziehen. Die Registry liest gültige Zuweisungen und
  beendet einzelne. Neue Pfade `…/transitions/{id}/claims` und `…/assignments`, Scope `ident:transitions.assign`. Schreibende Scopes
  stehen allein an einer eigenen Instanz der Registry, ihr Token gilt höchstens 90 Tage. `ident:instance configure --return=<Adresse>`.
  Migration `2026_12_28_000000`: Tabellen `transition_claims` und `transition_transfers`, neue leere Spalten an `role_assignments` und
  `module_instances`.
- **Übertritt, vierter Teil (#37, KONZEPT-IDENT UT7):** Rollen für ein einzelnes Kind (`transition_case`), sofern die Registry den
  Schulwechsel gemeldet hat. Sie entstehen nur mit der Bestätigung im Portal und enden sofort, wenn der Schulwechsel wegfällt. Die
  Kennung steht nur im Token der Registry; das Portal nennt «Einzelner Schulwechsel», und den Eintrag sehen nur die Rechteverwaltung
  der aufnehmenden Schule und die Person selbst.
- **Bisherige Rollen aus Modulen übernehmen (#159, Architektur KONZEPT-ROLLEN §8n):** Ein Modul übergibt Rollen, die es selbst
  geführt hat, als Vorschläge. Die Rechteverwaltung der Schule bestätigt die Übergabe im Portal mit frischem Passkey und entscheidet
  danach je Person. Nie entstehen mehr Rechte als bisher, und sensible Rollen brauchen eine zweite Person. Neuer Pfad
  `POST /api/v1/access/proposals`, Scope `ident:access.proposals`, Befehl `ident:proposals`. Ab Werk aus
  (`IDENT_ACCESS_PROPOSALS`, BETRIEB §9e). Migration `2026_12_28_020000`: drei neue Tabellen.
- **Rollen eines Moduls im Modul vergeben (#183, Architektur KONZEPT-ROLLEN §8m):** Wer an einer Schule dazu berechtigt ist,
  gibt, entzieht und setzt Rollen eines Moduls dort aus, wo gearbeitet wird; geprüft und gespeichert wird in Ident. Jeder
  Schritt braucht den Passkey auf einer Seite von Ident (`/rollen/…`), weitreichende Rollen zusätzlich eine zweite Person.
  Welche Rollen das sind, kennzeichnet das Modul (`access.assignable_roles`) und gibt die Schule frei
  (`ident:access-config draft --assignable=…`). Neu: `POST /api/v1/access/module-roles/people` und `…/steps`,
  `ident:module-role`. Im Portal: Seite «Rollen im Modul» (bestätigen, ablehnen, beenden, sichten), Freigabe auf der Seite des
  Moduls, Angaben bei der Person und im eigenen Bereich. Die Abfrage gelingt nur innert 15 Minuten nach einer
  Lieferung an die handelnde Person (VM22). **Ab Werk aus** (`IDENT_MODULE_ROLES`, Aussetzen eigens mit
  `IDENT_MODULE_ROLES_SUSPENDING`), Voraussetzungen in BETRIEB §9d. Migration
  `2026_12_28_010000`: neue Tabellen, eine leere Spalte, zwei weitere Arten von Meldeaufträgen.

### Behoben
- **Modulliste mit Token einer Person (#268):** `GET /api/v1/me/modules` wies jedes Token mit 401 ab, wenn die Kennungen der Schlüssel in
  Zitadel nur aus Ziffern bestehen, wie auf test. Jetzt gelten auch diese Schlüssel.

Aus der unabhängigen Prüfung der noch nicht veröffentlichten Teile #37, #159 und #183:
- **Rollen im Modul (#183):** Ein Antrag lässt sich nur einmal, nur mit den gezeigten Rechten und nur bei eingeschalteter Vergabe
  bestätigen; beim Bestätigen einer Aussetzung gelten alle Grenzen nochmals. Laufendes beendet nur, wer Rollen entziehen bzw. vergeben
  darf. Betroffene sehen auf der Seite nicht, wer gehandelt hat, und eine ausgesetzte Rolle steht nie als gültig da. Eine Kontosperre
  geht bei gleichzeitiger Vergabe nicht mehr verloren.
- **Vorschläge aus Modulen (#159):** Das Recht, im Modul zu vergeben, zählt beim Vergleich mit. Ein Antrag bei der zweiten Person heisst
  «Beantragt» statt «Übernommen». Rollen mit Grundlage fragen danach. Entscheide bleiben 5 Jahre im Protokoll und haben dort einen
  eigenen Filter. Migration `2026_12_28_030000`: neue leere Spalte an `access_proposals`.
- **Übertritt, einzelnes Kind (#37):** Auch das Protokoll der Schule und die Verwaltung eines Moduls verraten nicht mehr, wer eine solche
  Rolle hat.

### Geändert
- **Adressen von Modulen prüft der Core (#266):** Ident nutzt `eduksx/core` 0.20.0 und dessen `Fetch\SafeFetch` statt einer eigenen Prüfung.
  Zusätzlich gesperrt sind unter anderem der Metadatendienst von Azure, Gruppen- und Dokumentationsadressen. Neue Namen: `EDUKSX_FETCH_ALLOW_INTERNAL` und `EDUKSX_FETCH_PROXY`; die
  bisherigen (`IDENT_MODULES_ALLOW_PRIVATE`, `IDENT_MODULES_PROXY`) gelten weiter. Neu lassen sich einzelne interne Hosts freigeben, auch im
  Betrieb (`EDUKSX_FETCH_INTERNAL_HOSTS`, ab Werk leer). Ein Proxy erhält die geprüfte IP-Adresse statt des Namens (BETRIEB §15b). Keine Migration.
- **Rollenübergabe nur aus Modulen mit Schule beim Konto (#246, KONZEPT-ROLLEN UE5):** Module, die zum Konto keine Schule führen (heute das
  Glossary), können keine Rollen als Vorschläge übergeben. Die Freischaltung wird verweigert, offene Übergaben werden beim Wechsel geschlossen.
- **`eduksx/core` 0.19.0 (#243):** Ident läuft mit dem neusten Core; damit können die Module folgen. Vor dem Ausrollen
  `EDUKSX_COMMAND_CONTACT` setzen (BETRIEB §15a). Drei Migrationen `2027_01_01_…`: zwei neue Tabellen, neue leere Spalte und neue Tabelle
  beim Protokoll der Servicekonten.
- **Protokoll der Schule nur mit Zweck (#243):** Wer das Protokoll im Portal öffnet, wählt zuerst einen Zweck und gibt die
  Geschäftsnummer an. Beides gilt eine Stunde und steht bei jeder Abfrage im Protokoll. «Schritte des Betriebs» bleibt ohne Zweck offen.
- **Herkunft einer beendeten Zuweisung (#243, Architektur KONZEPT-IDENT IA16):** Das Modul erfährt nur noch «abgelaufen» oder «entzogen»
  mit Zeitpunkt, ohne Person, Rolle und Geltungsbereich, und nur 30 Tage lang. Danach ist die Zuweisung für das Modul unbekannt.
- **Protokoll der Servicekonten (#243):** Der Core löscht es selbst: Zugriffe nach 12 Monaten, Schritte der
  Verwaltung 5 Jahre nach dem Ende des Kontos oder Tokens (bisher alles nach 365 Tagen). `ident:instance prune-audit` löscht nur noch
  gesperrte Servicekonten entfernter Instanzen und lässt alte Anträge verfallen.
- **Störung beim Anmeldedienst (#243):** Das Portal nennt die Störung und die zuständige Stelle, wenn `EDUKSX_SIGN_IN_SUPPORT` gesetzt ist.
  Die Prüfungen der Anmeldung am Portal macht neu der Core.
- **Sicherheitsupdates:** `egulias/email-validator` 4.0.7, `nesbot/carbon` 3.17.0, `league/commonmark` 2.13.2 und `nette/utils` 4.1.7 schliessen
  bekannte Lücken, zwei davon mit hoher Einstufung.
- **`eduksx/core` 0.13.0 (#216):** Ident nimmt Steckbriefe mit den freiwilligen Schlüsseln `overview_roles` (Rechteübersicht) und
  `assignable_roles` (Rollen im Modul vergeben) an. Module ergänzen sie erst, wenn diese Fassung auf der Umgebung läuft. Keine Migration.
- **Schalter mit `off` oder `no` gelten als aus (#216):** Bisher schaltete jeder nicht leere Wert ausser `false` und `0` ein. Das gilt für
  alle Ja/Nein-Schalter `IDENT_…`; ein unbekannter Wert schaltet nichts ein. Umgebungen vor dem Ausrollen durchsehen: Ein
  Schalter mit einem anderen Wert als `true`, `1`, `on` oder `yes` ist danach aus.

## [0.4.0] – 2026-12-28

### In Kürze
Schulen können Rollen vergeben, die nur für einen Bereich und eine bestimmte Zeit gelten. Dafür gibt es neu ein Portal im Browser;
es ist ausgeschaltet, bis es erprobt ist. Anwendungen, die Ident nicht kennt, können niemanden mehr anmelden.

**Vor dem Ausrollen:** Alle Anwendungen und die Verwaltung des Anmeldedienstes eintragen und den Rückweg prüfen (BETRIEB §9c, #218).
Diese Version enthält auch 0.3.0, die nie einzeln erschien.

### Neu
- **Einheitlicher Einstieg für lokales Docker (#222):** `docker/lokal.sh --ohne-pull` baut und startet Ident, `--nur-bauen` baut
  nur das Image; `docker\aktualisieren.ps1` ruft ihn auf. Die Einmalpasswörter liegen neu auch im Docker-Volume und sind aus jedem
  Ordner auffindbar. Daten und Port bleiben.
- **Lokale Anmeldeseite im EduKSX-Aussehen:** Logo, Farben und Texte wie auf test, ohne den Namen des Anmeldedienstes und ohne
  Selbstregistrierung (`docker/lokal/gestaltung.php`).
- **Lokal anmelden:** `compose.yaml` startet Zitadel mit und richtet zwei erfundene Konten und eine freigeschaltete Schule ein.
  Einmalpasswörter in `docker/lokal/ausgabe/anmeldung.txt`, nur auf dem eigenen Rechner (README «Lokal in Docker»).
- **Portal: Kopf- und Fusszeile nach EduKSX-UI (#201):** Modulwechsel in der Kopfzeile mit den Modulen, in denen die Person an der
  gewählten Schule eine Rolle hat; «Quellcode (AGPL-3.0)» in der Fusszeile führt zum Quellcode der laufenden Version; die
  Übersicht aller Seiten heisst «Sitemap» und liegt unter `/portal/sitemap` (vorher `/portal/seiten`).
- **Lokal in Docker:** `docker compose up -d --build --wait` baut Ident aus dem Quellcode und startet es mit PostgreSQL auf
  `http://localhost:8081`, mit sichtbarem Portal; `docker\aktualisieren.ps1` holt vorher den neusten Stand von GitHub. Nur für
  den eigenen Rechner (README «Lokal in Docker»).
- **Portal zum Verwalten (#150, #151, Architektur KONZEPT-IDENT §3b):** Schulen verwalten ihre Personen und Rollen im Browser
  unter `/portal`: Vorschläge bestätigen, Rollen vergeben, beantragen, genehmigen, aussetzen, entziehen und überprüfen.
  Verwalten geht nur mit Passkey, jede Änderung mit einer Bestätigung der letzten 10 Minuten, nie am eigenen Konto. Ab
  Werk aus (`IDENT_PORTAL_ENABLED`) und je Schule erst nach der Freischaltung (BETRIEB §16). Migration
  `2026_12_24_000000`: neue Tabelle `invitations`, neue leere Spalten an `organizations` und `accounts`.
- **Rollen importieren (#186):** Liste aus Excel als CSV, Spalten frei zuordnen, Vorschau je Zeile. Die Datei bleibt im Browser.
- **Eigene Rollen und Zuordnung je Modul (#187):** erstellen, umbenennen, archivieren, als Liste einlesen; Änderungen an der
  Zuordnung zeigen vor dem Veröffentlichen, wie viele Personen betroffen sind.
- **Einladungen (#152):** Link je Person, einmal sichtbar und 14 Tage gültig. Den Link gibt die Schule weiter;
  mit `IDENT_PORTAL_MAIL` verschickt ihn Ident über SMTP mit TLS und informiert Betroffene über Bestätigung, Ablehnung und
  Entzug (#192). Ab Werk aus, vorher Vertrag mit dem Mailanbieter (BETRIEB §16b).
- **Betreiberbereich (#188):** Schulen, Freischaltung, erste Admin-Person, Module, Plattformrollen und Kontosuche. Zugang nur
  für Betreiberpersonen.
- **Betreiberpersonen im Portal (#188):** Eine beantragt, eine zweite genehmigt; entziehen kann jede allein. Die ersten zwei stehen
  in `IDENT_PORTAL_OPERATORS`. Migration `2026_12_24_020000`: neue Tabelle `portal_operators`, neue Spalte `modules.key_pending`.
- **Link und Code von zwei Betreiberpersonen (#188):** Sobald es zwei gibt, stellt niemand beides aus, auch nicht mit
  `ident:first-admin code`.
- **Module im Portal erfassen (#188):** abgeschaltet und ohne Schlüssel; den stellt nur `ident:module issue-key` auf dem Server aus.
- **Zweite Admin-Person (#188, Rollenkonzept E26):** Kann an einer Schule niemand sonst den Antrag genehmigen, bestätigt die
  vorgesetzte Stelle mit Link und Code; der Betrieb vermittelt nur. Migration `2026_12_24_010000`: neue Spalte
  `first_admin_requests.assignment_id`.
- **Erste Person einer Schule ohne Edulog (#188):** Der Betrieb lädt sie im Auftrag der Schule ein und bestätigt sie als Mitglied,
  nur solange die Schule keine Admin-Person hat. `ident:accounts add` legt das Konto einer Betreiberperson an.
- **Alte Admin-Rollen (#103):** `ident:assign admins` zeigt, wo Admin-Rolle der Zugehörigkeit und Zuweisung `org_admin` nicht
  übereinstimmen. Bei Schulen mit Portal führt allein die Zuweisung: `ident:confirm` macht dort niemanden zum Admin, auch nicht
  nach einem Vorschlag aus Edulog, und `ident:assign approve` verlangt für `org_admin` das Recht zum Genehmigen.
- **Sicherheitsprotokoll und Handlungen des Betriebs im Portal (#189), Pflichtseiten und Hilfe (#190).**
- **Konten nach abgelehntem Vorschlag:** Kommt ein Konto in 30 Tagen zu keiner Schule, löscht es der tägliche Lauf von
  `ident:accounts prune-unlinked`. Konten mit einer Zugehörigkeit, Zuweisung oder Plattformrolle sind nie betroffen.
- **Anwendungen ohne Eintrag (#174, Architektur KONZEPT-ANMELDUNG §4b OA10):** Eine Anwendung, die in Zitadel, aber nicht im
  Modulverzeichnis steht, erhält kein Token. Ausgenommen sind nur die Anwendungen des Anmeldedienstes selbst
  (`ident:login-client`, Aufnehmen und Entfernen mit zweiter Person), nie mit Organisationen oder Rollen.
  `ident:login-client unlisted` zeigt je Tag, welche Anwendungen ohne Eintrag angefragt haben, ohne Angaben zu Personen. In den
  Vorabversionen vor 0.4.0 meldet Ident nur und liefert keine Organisationen und Rollen (`IDENT_UNLISTED_CLIENTS`); ab der
  fertigen 0.4.0 weist es immer ab. **Vor 0.4.0 belegen**: Anmeldung an der Verwaltung von Zitadel bei gefüllter Liste und der
  Rückweg bei stehendem Ident (BETRIEB §9c, KONZEPT-ANMELDUNG PP16). Migration `2026_12_23_100000`: zwei neue Tabellen.
- **Zweite Person bei neuen Plattformrechten (#173, Architektur KONZEPT-ROLLEN §8k FS9):** Gewinnt eine Plattformrolle durch
  eine neue Fassung des Manifests geschützte Rechte, beantragt `ident:module approve-access` die Fassung nur noch; eine
  zweite Person ohne diese Rolle bestätigt mit `confirm-access`. Weniger Rechte gelten weiter sofort. Migration
  `2026_12_23_090000`: neue Spalten in zwei Tabellen; Vermerke `link_email` aus 0.4.0-beta.6 fallen weg.
- **Bestandsabgleich je Konto ohne Organisation (#169, Architektur KONZEPT-BESTANDSABGLEICH BA17):** Eine Instanz fragt
  entweder mit oder ohne `organization_id`. Die Form ohne Organisation ist für Installationen gedacht, die beim Konto keine
  Schule speichern; der Betrieb schaltet sie je Instanz frei (`ident:instance form`, zweite Person bestätigt mit
  `approve-form`). Gemischte oder nicht erlaubte Form: 422. Migration `2026_12_23_070000`: neue Spalten an den Instanzen.
- **Vermerke je Anwendung (#170, Architektur KONZEPT-ANMELDUNG OA4, VK13):** `ident:client allow … login_only` erlaubt ein
  Token ohne Rollen für Module, die Ident nur zum Anmelden nutzen, `link_email` die E-Mail-Adresse beim Verknüpfen. Nur
  durch den Betrieb, mit Auftrag und Eintrag im Sicherheitsprotokoll; `link_email` bestätigt eine zweite Person (FA8). Migration `2026_12_23_080000`: eine neue Tabelle.
- **Freigegebener Stand der Rechte (#166, Architektur KONZEPT-IDENT IA10, KONZEPT-ROLLEN §8k):** `GET /api/v1/access/state`
  liefert mit `released=1` je Modulrolle die freigegebenen Rechte mit Fingerabdruck, für die Plattform die genehmigte
  Fassung. Der Core kann neue Rechte aus einem Update damit zurückhalten, bis die Schule sie freigibt (Core #468). Ohne
  den Parameter bleibt die Antwort gleich.
- **Beginn einer Zuweisung im Token (#168, Architektur KONZEPT-ROLLEN §8h MX22):** Einträge aus Zuweisungen und
  Plattformrollen tragen `valid_from`, den Tag, seit dem sie ununterbrochen gelten, höchstens 30 Tage zurück. Module
  prüfen damit die Wartefrist der zweiten Person. Ab Werk aus, je Modul mit `IDENT_VALID_FROM_MODULES`, sobald dessen Core
  das Feld kennt (BETRIEB §13). Migration `2026_12_23_060000`: je eine neue, leere Spalte in zwei Tabellen.
- **Feste Organisation je Anwendung (#162, Architektur KONZEPT-ANMELDUNG §4b, OA2, OA4, OA8):** Die Anwendung einer
  Schul-Installation gehört in Ident fest zu einer Organisation und einem Modul (`ident:binding`, Antrag und Bestätigung
  durch zwei Personen). Tokens tragen dann nur diese Organisation; ohne Zuweisung dort gibt es kein Token. Einmal
  zugeordnet, dient die Anwendung nie einer anderen Schule und nie wieder ohne Zuordnung. Migration `2026_12_23_050000`:
  eine neue Tabelle. Voraussetzung ist `interruptOnError` am Ziel in Zitadel (BETRIEB §9a).
- **Zugangsrolle eines Moduls (#161, Architektur KONZEPT-ROLLEN §8j, RO27):** Ein Modul darf eine Modulrolle ohne Rechte
  führen (im Glossary `member`), damit Mitarbeitende bei der ersten Anmeldung ein Konto erhalten. Ident gibt sie nur aus,
  wenn die Schule sie je Funktionsrolle freigegeben hat (`ident:access-config draft --access=…`, immer mit zweiter
  Person), nie für Lernende und Erziehungsberechtigte, nie vererbt und nie als Teil eines Updates. Manifeste mit mehr als
  einer Zugangsrolle oder mit der Zugangsrolle ausserhalb der Mitarbeitenden weist Ident ab. Migration
  `2026_12_23_040000`: eine neue, leere Spalte.

### Geändert
- **Rolle in der Organisation folgt der Zuweisung (#150, #103):** Bei Schulen mit Portal führt `ident:assign prune` alle fünf
  Minuten nach, ob eine Person Organisations-Admin ist (Beginn, Ablauf, Sperre). Über Befehle entstandene Admin-Rollen bleiben.
- **Zugangsrolle im Manifest gekennzeichnet (#180, Architektur KONZEPT-ROLLEN §8j GR1, Core #493):** Zugangsrolle ist nur noch
  die Modulrolle, die das Manifest mit `access_role` nennt; «ohne Rechte» genügt nicht mehr. Jede andere Rolle ohne Rechte
  ist nur für Funktionen der Governance zulässig, sonst weist Ident das Manifest ab. Eine schon genehmigte Fassung ohne
  Kennzeichnung gilt weiter, aber ohne Zugangsrolle; die Freigabe der Schule wirkt wieder, sobald eine Fassung mit
  Kennzeichnung derselben Rolle genehmigt ist. **Reihenfolge:** zuerst Ident, dann das Modul (BETRIEB §13).
- **eduksx/core auf `^0.12.0`** (v0.12.0, #211): Migration `2026_12_23_110000` (ein Index). Neu stehen
  zugelassene Abrufe der Module im Protokoll der Servicekonten, als technische Zugriffe höchstens einmal je Instanz und Stunde
  (`technical_scopes`, Core #446). Nach dem Zurückspielen einer Sicherung enden alle Sitzungen, bevor Löschregister und weitere
  Schritte laufen (Core #524).
- **Fachliche Plattformrollen (#177, Architektur KONZEPT-ROLLEN §8k FS9 b):** Kennzeichnet eine neue Fassung des Manifests eine
  Plattformrolle neu als fachlich oder bringt sie eine neue fachliche Plattformrolle mit geschützten Rechten, bestätigt eine
  zweite Person ohne diese Rolle. Das gilt auch für die erste Freigabe eines Moduls.
- **Vermerk für die E-Mail-Adresse (#177, Architektur KONZEPT-ANMELDUNG FA8):** Das Entfernen verlangt einen Grund
  (`--reason`), das Protokoll nennt beim Setzen beide Personen.
- **«Nur Anmeldung» ohne Berechtigungsmanifest (#170, OA4 c):** Auch ein Modul ohne freigegebenes Manifest erhält mit dem
  Vermerk nur das Token ohne Rollen und Organisationen, nie Claim Version 1.
- **Ohne Zuweisung kein Token (#170, OA4, OA7):** Bei Modulen mit Berechtigungsmanifest endet die Anmeldung, wenn die Person
  dort keine Rolle hat oder Ident sie nicht kennt, ausser die Anwendung ist als «nur Anmeldung» vermerkt; Lernende,
  Erziehungsberechtigte und in Ident unbekannte Personen erhalten auch dann keines. `eduksx_orgs` nennt nur noch die Organisation des Tokens. **Vor dem
  Einspielen prüfen**, welche Module Ident nur zum Anmelden nutzen, und gleich danach den Vermerk setzen (BETRIEB §9b).
- **Name und Adresse nur nach Freigabe (#170, FA8):** Verlangt eine Anwendung Profilangaben, bevor die Schule die
  Zugangsrolle des Moduls freigegeben hat, gibt es kein Token. Das trifft auch Module ohne Berechtigungsmanifest: vor dem
  Einspielen die angeforderten Scopes aller Anwendungen prüfen. Zitadel legt die Angaben selbst ins Token, Ident kann sie
  dort nicht entfernen.
- **Konfigurationsversion (#166, FS3):** Sie ändert sich mit jeder Freigabe, auch wenn nur Rechte innerhalb einer
  Modulrolle dazukommen; bisher blieb sie dann gleich.
- **Kein Token statt eines Tokens ohne Rollen (#162, OA4):** Bei Modulen mit Berechtigungsmanifest endet die Anmeldung, wenn
  die Person an mehreren Schulen Zuweisungen für das Modul hat und keine Organisation bestimmt ist, wenn sie an der
  angeforderten keine hat oder wenn ihr Konto gesperrt ist. Zugehörigkeiten ohne Zuweisung zählen nicht mehr.
- **eduksx/core auf `^0.11`** (v0.11.0, #149): Das geplante Aufräumen nach Frist (Sicherheitsprotokoll, Protokollpakete,
  Sicherungen) und das Beenden des befristeten Debug laufen wieder; mit 0.10 brachen die Befehle ab (Core #401). Beim ersten Lauf entfernen sie
  alles, was inzwischen fällig ist. Referenzen auf Konten im Sicherheitsprotokoll tragen neu ein Salz je Eintrag, das mit
  dem Eintrag nach Frist geleert wird; eine Kontolöschung lässt die Einträge wie bisher bis zum Ablauf der Frist stehen.
  Migrationen `2026_12_23_030000`, `030100` und `030200`: neue, leere Spalten und ein Index; `030200` beendet Sitzungen,
  die mit einem Zugangscode allein begonnen haben (Ident stellt keine solchen Codes aus). **Kein Weg zurück auf Core
  0.10** (bis 0.4.0-beta.2) mit derselben Datenbank: Prüfung und Leeren des Sicherheitsprotokolls schlagen dort fehl.
- **eduksx/core auf `^0.10`** (v0.10.0): Das Sicherheitsprotokoll erhält die Spalten für leerbare Angaben
  (Migration `2026_12_19_000100`, DB-Standard A7a Regel 10): nur neue, leere Spalten, abwärtsverträglich.
- **Basis-Images mit Digest (#119):** PHP, Composer und Node im `Dockerfile` sind auf einen Digest festgelegt. Dependabot
  schlägt neue Stände wöchentlich als PR vor; neue PHP- und Node-Versionen sind ausgenommen (eigenes Issue). BETRIEB §15.
- **Blueprint-Abweichungen behoben (#60):** `codeql-erweitert.yml` auf Stand 0.15.0, Ausnahme für die Sitemap begründet (Dienst ohne eigene Oberfläche).
- **Core-Updates über Dependabot statt Renovate (#60):** `eduksx/core` kommt von Packagist, darum schlägt Dependabot neue
  Versionen vor, als eigenen PR und ohne Wartezeit. `renovate.json` entfällt, die Renovate-App braucht es hier nicht.
- **Startseite:** `/` zeigt statt der Laravel-Willkommensseite eine schlichte Informationsseite mit einem Link (`IDENT_HOME_URL`, `IDENT_HOME_LABEL`; Standard EduKSX-Homepage), ohne Sitzung, Cookies und Skripte (#110, #112). Dazu ein Link über die ganze Breite und Kacheln je Anwendung (`IDENT_HOME_TILES`) mit Farben und Icons aus EduKSX-UI.
- **eduksx/core auf `^0.9`** (v0.9.0): Die Ereignisse werden gegen die Schemas aus Core 0.9 geprüft, mit `subject` in den Ereignissen zu Zugehörigkeiten und Rollen (#87).
- **eduksx/core auf `^0.9`** (v0.9.0) statt `dev-main`: Halt (`Security\SecurityHolds`) aus dem veröffentlichten Stand (#96).
- **Tests ohne Netz:** Nicht vorgetäuschte Aufrufe scheitern sofort, statt eine fremde Adresse anzuwählen; die automatische
  Prüfung dauert so wenige statt über 30 Minuten.
- **Konformitätstest zu Rollen (#29):** Ident führt keine eigenen Rollen und Rechte; ein Test hält das fest, statt die
  abgelösten Standardrollen zu verlangen.
- **Modulrollen (#118):** Beim Speichern bleiben unveränderte Rollen einer Zugehörigkeit stehen, statt neu angelegt zu werden.

### Neu
- **Zugriffstoken für Dienste (#132, Plattform S2, Core #417):** `ident:service` führt, welcher Dienst in welchem Modul
  welche Scopes hat, für eine Organisation oder die Plattform: Antrag mit zweiter Person, Freigabe der ADV bei
  mehr als technischen Rechten, höchstens 12 Monate (privilegiert 90 Tage). Das Zugriffstoken eines Dienstes enthält damit `scope` und
  die Art `service`; ohne Eintrag enthält es keine Claims. Personen erhalten beides nie.
- **Verantwortung und Ablauf bei Diensten (#132, KONZEPT-ROLLEN §8i DT5, DT7, DT8):** Jeder Eintrag nennt Zweck und
  verantwortliche Person. Wird ihr Konto gesperrt, ist es auch der Dienst; hat sie keinen Zugang mehr, wird er nach
  30 Tagen gesperrt (privilegiert nach 7). `ident:service responsible` trägt eine neue Person ein, `rotated` hält den
  Wechsel des Geheimnisses fest. Sperre und Entzug gehen in den Sperrstand des Zielmoduls, der Ablauf ins Sicherheitsprotokoll.
  Migration `2026_12_23_010000`: nur neue, leere Spalten.
- **Herkunft einer Zuweisung (#36, T5, Rollenkonzept E53):** `GET /api/v1/access/assignments/{id}?organization_id=…` (Scope
  `ident:access.assignments`) nennt einem Modul Funktionsrolle, Geltungsbereiche, Gültigkeit und Zustand der Zuweisung hinter
  seinen Modulrollen, nach `spec/v2/access-assignment`. Jeder Abruf steht im Sicherheitsprotokoll. Neue Einstellung
  `IDENT_ACCESS_ASSIGNMENTS_PER_MINUTE`. IDs in Geltungsbereichen haben neu höchstens 100 Zeichen (Vertrag).
- **Überprüfung zum Schuljahreswechsel (#36, T7, E28, E48):** `ident:assign review` bestätigt, `due` zeigt offene
  Bestätigungen. Ab 1. Juni erinnert ein Meldeauftrag je Organisation, 30 Tage nach Schuljahresbeginn sperrt der tägliche
  Lauf Versäumtes. Der letzte Organisations-Admin und die letzte genehmigende Stelle werden nur gemeldet.
- **Anpassung durch die Schule (#36, T6, R4, R15, R39, R40, E74):** `ident:access-config` führt je Schule und Modul die
  Zuordnung der Funktionsrollen (entwerfen, prüfen mit Wirkung, zweite Person, veröffentlichen) und eigene Rollen
  `org.<bereich>.<rolle>`. Erweitert ein Update die Vorlage, wartet das auf die Schule; Entferntes gilt sofort. Jede neue
  Konfiguration erhält eine eigene Version und geht als `ident.access.changed` (`configuration`) an das Modul.
- **Passkey-Pflicht (#118, KONZEPT-ANMELDUNG PP7, PP10, PM1–PM4):** `ident:passkey` schaltet die Pflicht je Organisation
  und für Plattformrollen ein (ab Werk aus, erst nach bestandener Erprobung) und führt befristete Ausnahmen. Das
  ID-Token enthält neu `eduksx_passkey_required` (Wahrheitswert), nie das Access-Token.
- **Stand der Durchsetzung je Instanz (#130, PD1–PD9):** Ident liest `auth.passkey_enforcement` alle 15 Minuten, zeigt den
  Stand und meldet Rückfälle; Instanzen erhalten mit `ident:instance configure` eine eigene Adresse und einen eigenen
  Client. Steckbriefe mit dem Feld `auth` werden angenommen.
- **Plattformrollen (#36, T8, R45, E41, E61, E62, E87, E88):** `ident:platform` führt je Modul die Rollen des
  Plattformbetriebs: Antrag mit zweiter Person (anderes Konto, anderes Kürzel), höchstens 12 Monate, Überprüfung alle 6
  Monate; fachliche Rollen in der leichten Stufe mit nachträglicher Sichtung. Eigener Claim `eduksx_platform` und eigener
  Sperrstand `GET /api/v1/access/state?context=platform`.
- **Erster Organisations-Admin (#36, T8, E25, E48, E54):** `ident:first-admin` erfasst Auftrag, Konto und bestätigende
  Stelle; diese bestätigt auf `/bestaetigung` mit Link und Einmalcode über zwei Kanäle. Gültig 14 Tage, einmal
  verwendbar. Baustein «Zugang ohne Konto» aus `eduksx/core`, neue Einstellung `EDUKSX_GUEST_ACCESS_KEY` (freiwillig).
- **Image für den Betrieb (#108, Operation #186):** `Dockerfile` (PHP 8.5 mit Apache, PostgreSQL), Startskript
  `docker/entrypoint.sh` mit den Rollen `web`, `worker` und `scheduler` (`IDENT_ROLE`). Nur die Instanz mit
  `IDENT_MIGRATE=true` migriert und gleicht danach das Löschregister ab, die zweite wartet auf die Migration.
  Workflows `image.yml` (GHCR, signiert, mit Herkunftsnachweis) und `test-freigeben.yml` (Tag `:test`). BETRIEB §15.
- **Besetzung als Stufe (#102, Architektur KONZEPT-IDENT IA8):** `POST /api/v1/access/staffing` (Scope
  `ident:access.staffing`) nennt einem Modul nur die Stufe (none, one, many) der Personen mit dem Recht der
  eingeschränkten Bearbeitung bzw. für den Halt und ob in den letzten 30 Tagen ein Entzug lag; Entzüge ohne Konto in
  `access_losses`. Neue Einstellungen `IDENT_ACCESS_STAFFING_PER_MINUTE`, `IDENT_ACCESS_STAFFING_PER_ORG_HOUR`.
- **Halt-Recht und Meldeaufträge (#95, KONZEPT-ROLLEN HI4, HI5, HI12):** Schulpräsidium nur mit zweiter Person;
  `ident:assign approve` verlangt für Halt-, Einschränkungsrecht und Schulpräsidium `--confirmation` und zeigt die
  übrigen Berechtigten; Meldeaufträge an die Schule mit `ident:notice list/done/check/report` (BETRIEB §14).

- **Pläne abgelegt (`docs/plan/`):** Drei abgeschlossene Arbeitspläne (#84, #91, #92) mit der Prüfung gegen den Stand vom 18.12.2026 für die spätere Dokumentation.

- **Zuweisungen von Funktionsrollen, Claim Version 2 und Sperrstand (#36, Etappe 3, Teil T1–T4):** Register der Rechte
  aus dem Abschnitt `access` des Steckbriefs (E24, Architektur IA7), neue Fassungen erst nach
  `ident:module approve-access` (E74). Zuweisungen mit Geltungsbereich und Gültigkeit über `ident:assign` (nur mit
  Auftragsreferenz und Betreiberkürzel), Regeln aus `eduksx/core` (R44): zweite Person bei eigener oder sensibler
  Zuweisung und immer beim Recht `access.audit.hold` bzw. `*.restrict_processing`, Funktionstrennung, letzter
  Organisations-Admin nur sperrbar. Claim `eduksx_roles` Version 2 für Module mit freigegebenem Manifest: ein Modul aus
  der Client-ID (`ident:module set-client`), eine Organisation (Scope `urn:eduksx:org:<ID>`), Selbstprüfung mit
  `RoleClaim::read`; alle anderen Module behalten Version 1. Sperr- und Versionsdienst: `ident.access.changed` an das
  betroffene Modul und `GET /api/v1/access/state` (Scope `ident:access.state`). Bestehende Organisations-Admins erhalten
  eine Zuweisung `org_admin`. Neue Einstellungen `IDENT_ASSIGNMENT_RETENTION_YEARS`, `IDENT_ACCESS_STATE_PER_MINUTE`.
  Endet eine Zugehörigkeit, enden ihre Zuweisungen; Anträge verfallen nach 90 Tagen; Kontosperren aus Zitadel nach
  Ursache. Noch offen: Eintrag `configuration/replaced` bei neuer Freigabe (T6), Abgleich Admin und `org_admin` (#103).
  Braucht eduksx/core `^0.9`.
- **Halt auf dem Sicherheitsprotokoll von Ident (#96, KONZEPT-ROLLEN §8a HI11):** `php artisan ident:hold` zum
  Beantragen, Bestätigen, Ablehnen, Verschieben und Aufheben eines Halts. Bestätigt wird durch eine zweite
  Betreiberperson, und wer von der Auswahl erfasst ist, ist ausgeschlossen (auch beim Ablehnen). Anträge gehören zur
  Fristkategorie `holds` (`eduksx.security_log.categories`); überfällige Halte erscheinen als
  `ident.security_hold.overdue` im Morgenbericht. Grundlage ist `Security\SecurityHolds` aus
  eduksx/core. Neue Migrationen aus eduksx/core: `security_holds`, `security_hold_entries`, `security_target_ends`,
  `security_hold_requests` und neue Spalten in `security_events`. Betrieb: `docs/BETRIEB.md` §12. Vorläufig
  `eduksx/core: dev-main as 0.9.0`; vor dem Merge auf `^0.9`.

- **Bestandsabgleich `POST /api/v1/accounts/status` (#92, KONZEPT-BESTANDSABGLEICH §4.1):** Ein Modul fragt mit dem
  Dienst-Token seiner Instanz (#91) nach dem Stand von höchstens 500 Paaren aus `subject` und Organisation. Antwort je
  Paar `active`, `unassigned`, `removed` oder `unknown`, dazu `state_id`. Organisationen ausserhalb der Instanz sind
  immer `removed`. Begrenzung je Instanz und Stunde, Warnung bei vielen `unknown`, Fehler ohne Werte aus der Anfrage,
  Protokoll nur mit Anzahlen. Schalter `IDENT_ACCOUNTS_STATUS_ENABLED` (Vorgabe aus). Steckbrief: `scopes_offered`
  `ident:accounts.status`. Neu `ident:deletion-register renew-state`. Betrieb: `docs/BETRIEB.md` §11.

### Sicherheit

- **Löschregister verschlüsselt und nach dem Zurückspielen angewendet (#84, DB-Standard B3 Nr. 2–4):** Jede Zeile des
  Löschregisters wird mit `IDENT_DELETION_REGISTER_KEY` verschlüsselt (in Produktion Pflicht). Klartextzeilen bleiben
  lesbar, bis `ident:deletion-register encrypt-legacy` sie umwandelt. Neue Tabelle `ident_state` mit Zähler, Wächterkennung
  und `state_id`. Ident erkennt eine zurückgespielte Datenbank. Bis das Register angewendet ist, meldet `/health` die
  kritische Prüfung `deletion_register` als `fail` (503), `api/*` antwortet mit 503, und Zeitplan, Betreiberbefehle und
  Zustellung ruhen. `php artisan ident:deletion-register tick` (jede Minute) wendet das Register an. Dabei werden Konten
  erneut gelöscht und Löschereignisse erneut gesendet, und es gibt eine neue `state_id`. Weitere Befehle: `status`,
  `apply`. Betrieb: `docs/BETRIEB.md` §10.
- **Dienst-Tokens je Instanz eines Moduls (#91, Bestandsabgleich BA5, BA9):** Instanzen mit eigenem Servicekonto aus
  eduksx/core (Token `ident_sa_…`, nur Hash, Ablauf, Wechsel mit Überlappung, Sperre, Audit) und zugeordneten
  Organisationen; Befehl `php artisan ident:instance`, Middleware `ident.instance` (Modul, Instanz und Organisationen
  nur aus dem Token). Recht `ident.operate` nur für die Betreiberperson im Befehl. Audit nach 365 Tagen gelöscht.
  Grundlage für `POST /api/v1/accounts/status` (#92). Neue Tabellen `module_instances`, `module_instance_organizations`
  und die Servicekonten-Tabellen aus eduksx/core.
- **Gescheiterte Lösch- und Entzugsereignisse an den Betrieb (#88, Plan S3 K7):** `php artisan ident:events report`
  (täglich 06:30 Zürich) meldet endgültig nicht zugestellte `ident.user.deleted`, `ident.organization.deleted`,
  `ident.membership.removed` und `ident.role.changed` je Art und Modul als `ident.events.undelivered` (Stufe error,
  erscheint im Morgenbericht); `ident:events prune` meldet mit `ident.events.dropped` (Stufe critical), wenn ein
  solches Ereignis nach 30 Tagen gelöscht wird. Nur Art, Modul, Anzahl und Zeitpunkt, keine Kennung und keine IDs.
  Erneut zustellen: `docs/BETRIEB.md` §8. Arten in `ident.events.report_types`.
- **Nie verknüpfte Konten werden gelöscht (#81, Risiko I13):** Ein Konto, dessen Anmeldung nach dem Vorschlag über
  Edulog nie abgeschlossen wurde (kein `subject`), wird nach `IDENT_UNLINKED_ACCOUNT_DAYS` Tagen (Vorgabe 30) samt
  Zugehörigkeiten gelöscht, auch schon bestätigten: Befehl `ident:accounts prune-unlinked`, täglich 03:45. Neu:
  Löschregister nach DB-Standard B3 (`IDENT_DELETION_REGISTER`, in Produktion Pflicht; eine Zeile JSON je
  Kontolöschung mit pseudonymer Konto-UUID, keine Klartextdaten), auch für `user.removed`. Beim Löschen eines Kontos
  entfallen auch die Einträge der Historie zu seinen Zugehörigkeiten.
- **Konto erst mit dem ersten Vorschlag (#82, Risiko I14):** `POST /api/v1/zitadel/claims` legt kein Konto mehr an.
  Wer sich ausserhalb von Edulog anmeldet oder dessen Schule nicht aufgenommen ist, erhält leere Claims; Ident speichert
  nichts über ihn. Bestehende Konten bleiben.
- **Betreiberbefehle nachvollziehbar (#77):** Ändernde Befehle (`ident:confirm`, `ident:revoke`, `ident:roles`,
  `ident:organization`, `ident:module` ausser list/show/refresh, `ident:events retry`) verlangen das Kürzel der
  Betreiberperson (`--operator=` oder `IDENT_OPERATOR`) und schreiben einen Eintrag ins Sicherheitsprotokoll von
  eduksx/core (`security_events`, hash-verkettet, 1 Jahr) – nur IDs und Modulschlüssel, nie Signaturschlüssel.
- **Schlüsselwechsel mit Frist (#76):** Der bisherige Signaturschlüssel eines Moduls gilt nach `rotate-key` höchstens
  `IDENT_MODULES_ROTATION_DAYS` Tage (Vorgabe 7); das tägliche Auffrischen schliesst abgelaufene Wechsel ab,
  `ident:module list` zeigt ihr Alter.
- **Bindung an die geprüfte Adresse auch bei gesetztem Proxy (#78):** Abrufe bei Modulen gehen ohne
  `IDENT_MODULES_PROXY` direkt an die geprüfte Adresse und ignorieren `HTTPS_PROXY`; mit Proxy muss dieser interne Ziele
  selbst sperren. Der Betrieb (MarKusSX-Operation) sieht heute keinen ausgehenden Proxy vor.

### Neu

- **Folgenabschätzung ausgefüllt (#68):** `docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md` mit Notwendigkeit, vierzehn bewerteten
  Risiken, Massnahmen und Ergebnis (Entwurf, Prüfung durch Fachperson offen). Die Unterlagen für die Vorabkontrolle
  liegen gemeinsam mit dem Rollenmodell in EduKSX-Core (`docs/vorabkontrolle/`).
- **Modulverzeichnis (#8, Plattform S4/S5):** Tabelle `modules` mit Modulschlüssel (nur aus dem Modulregister),
  Basisadresse, Webhook-Ziel (Vorgabe: Empfangspfad von eduksx/core), Signaturschlüssel (verschlüsselt, beim Wechsel
  zwei gültig), aktiv/inaktiv und dem zuletzt geprüften Steckbrief. Befehl `ident:module` (add, list, show, refresh,
  rotate-key, finish-rotation, deactivate, activate). Der Steckbrief wird gegen `module-manifest.schema.json` geprüft,
  `roles` und `events_consumed` daraus übernommen und täglich aufgefrischt; bei einem Fehler bleibt der letzte gültige.
  SSRF-Schutz: nur HTTPS auf Port 443, keine Zugangsdaten in der Adresse, nur öffentliche Adressen (auch IPv6-Formen
  mit eingebetteter IPv4-Adresse, CGNAT u. a. gesperrt), Abruf an die geprüfte Adresse gebunden, ohne Weiterleitungen,
  mit Zeit- und Grössenlimit; `IDENT_MODULES_ALLOW_PRIVATE` wirkt nie in `production`.
- **Modulliste der Person (#64, Plattform S7):** `GET /api/v1/me/modules?organization=<UUID>` liefert die aktiven
  Module, in denen die angemeldete Person in dieser Organisation eine Rolle hat – nur Schlüssel, Name, Adresse und
  Symbol (`icon` aus dem Steckbrief), keine Rollen, `Cache-Control: no-store` (Auflage D5). Anmeldung mit dem
  Access-Token der Person aus Zitadel (Entscheid 18.12.2026): Prüfung von Signatur (JWKS), `iss`, `aud`, `exp` ohne
  Zusatzpaket. Neu: `IDENT_API_AUDIENCE` (Projekt-ID in Zitadel), optional `IDENT_JWKS_URL`.
- **Ausgangswarteschlange der S4-Ereignisse (#9):** Tabellen `outbox_events` und `event_deliveries`. Ereignisse als
  CloudEvents 1.0 (UUID v7, `source` = `IDENT_EVENTS_SOURCE`), vor dem Speichern gegen `event.schema.json` geprüft und
  in derselben Transaktion wie die Änderung geschrieben; zugestellt wird nach dem Commit über die Warteschlange, nur an
  aktive Module, die die Art in `events_consumed` führen. Signatur `EduKSX-Signature` mit dem Schlüssel des Moduls
  (beim Wechsel mit beiden). Wiederholung nach 1, 5, 15 Min., 1, 3, 6, 12 und 24 Std., danach «fehlgeschlagen» mit
  Meldung. Jeder Versuch wird unter Sperre beansprucht (keine Doppelzustellung, unerwartete Fehler zählen als
  Fehlversuch). Befehl `ident:events` (list, retry, deliver-due jede Minute, prune täglich: zugestellte Ereignisse nach
  7 Tagen, übrige nach höchstens 30). Protokolle nur mit Ereignis-ID, Art und Modulschlüssel.
- **Ereignisse auslösen (#10):** `ident.user.deleted` (Zitadel `user.removed`), `ident.user.disabled`
  (`user.deactivated`, `user.locked`), `ident.user.updated` (`user.reactivated`, `user.unlocked`,
  `user.human.profile.changed`, `user.human.email.changed`, `user.username.changed`; Zuordnung in
  `ident.events.zitadel`, diese Ereignisse in Zitadel abonnieren), `ident.organization.created`/`.updated`/`.deleted`
  aus `ident:organization` (neu `--delete` mit Rückfrage), `ident.membership.added` beim Bestätigen,
  `ident.membership.removed` beim Ablehnen einer bestätigten Zugehörigkeit, `ident.role.changed` je Modul mit
  geänderten Rollen, nur an dieses Modul. `data` nur mit IDs und Rollen; Konten ohne Zitadel-Kennung erzeugen keine
  Personen-Ereignisse.
- **Zugehörigkeit entziehen und Rollen ändern (#11):** `ident:revoke <id>` entzieht eine bestätigte Zugehörigkeit
  (Status «abgelehnt», Rollen weg) und meldet `ident.membership.removed` sowie `ident.role.changed` mit leeren Rollen;
  `ident:roles <id> --set=modul:rolle …` bzw. `--clear` ersetzt die Modulrollen und meldet `ident.role.changed`. Beides
  wirkt beim nächsten Token und steht in der Historie.
- **traceparent weitergeben (#51):** Ereignisse tragen den W3C-Kontext `traceparent` (CloudEvents-Erweiterung) der
  auslösenden Anfrage bzw. des Befehls; Abruf des Steckbriefs und Zustellung senden `traceparent` und Request-ID mit.
  Eingehende Anfragen von Zitadel übernehmen einen vorhandenen Kontext (eduksx/core), sonst beginnt ein neuer.
- **Historie der Zugehörigkeiten (#13, DB-Standard A7, B2):** Vorschlag, Bestätigen, Ablehnen und jede Änderung der
  Modulrollen stehen in `data_changes` (Baustein aus eduksx/core) – wer (Organisations-Admin mit Konto-ID oder
  Plattform), wann, Werte vorher/nachher. Die Modulrollen erscheinen als ein Eintrag `module_roles` an der
  Zugehörigkeit. Ausgabe mit `php artisan ident:history <id>`. Wird ein Konto in Zitadel gelöscht, entfällt sein
  Bezug als handelnde Person in der Historie.

### Sicherheit

- **Brücke ausfallsicher für zwei Instanzen (#62, B5):** Konto anlegen und Edulog-Konto verknüpfen sind fest gegen
  gleichzeitige Aufrufe (`createOrFirst`, bedingtes UPDATE). Eine bereits gesetzte, andere Zitadel-Kennung wird nicht
  mehr überschrieben (`409 account_link_conflict`, Protokoll nur mit Konto-UUID); ein Aufruf ohne Kennung wird mit
  `400 missing_subject` abgewiesen statt ein Konto ohne Kennung anzulegen.

### Doku

- **Betrieb (#62):** `docs/BETRIEB.md` mit Massnahmen B1–B8, `/health` als Zustandsprüfung des Proxys (B2), Verhalten
  bei Totalausfall (B6) und Auflagen der Datenschutzprüfung; Regel «Migrationen abwärtsverträglich» in AGENTS.md (B4);
  DSFA und Verzeichnis nachgeführt.

### Geändert

- **`subject` in Zugehörigkeits-Ereignissen (#87, Plan S3 K5):** `ident.membership.added`, `ident.membership.removed`
  und `ident.role.changed` tragen neben `user_id` die Zitadel-Kennung `subject`, damit ein Modul den Entzug seinem
  Konto zuordnet. Konten ohne abgeschlossene Anmeldung haben keine Kennung; ihre Ereignisse bleiben ohne `subject`.
  Braucht eduksx/core 0.9 (Schema S4 aus EduKSX-Architektur #257).
- **Laravel-Workflows entfernt (#70):** `issues.yml`, `pull-requests.yml`, `update-changelog.yml` und
  `dependabot-auto-merge.yml` (riefen `laravel/.github` auf) sind nie gelaufen und brachen bei jedem Ereignis mit
  `startup_failure` ab. Die Abläufe übernehmen die Workflows des GitHub-Blueprints.

### Behoben
- **Eigene Module (#203):** `GET /api/v1/me/modules` nennt auch Module, zu denen die Person über eine Zuweisung Zugang hat, und für ein
  gesperrtes Konto keine mehr. Module, bei denen die Schule an keiner Instanz eingetragen ist, fehlen in der Abfrage und im
  Modulwechsel des Portals, denn dort erhielte die Person kein Token.
- **Kein Zugriffsprotokoll von Apache (#198):** Das Image schrieb jeden Aufruf mit IP-Adresse und Pfad ins Protokoll des
  Containers. Das ist ausgeschaltet; der Build bricht ab, wenn eines eingeschaltet ist.
- **Bestandsabgleich mit Funktionsrollen (#169):** Personen, deren Rollen aus Funktionsrollen stammen (Claim Version 2),
  meldete Ident als «ohne Zuweisung» (`unassigned`). Jetzt zählen bei Modulen mit Berechtigungsmanifest die Zuweisungen
  und Plattformrollen, auch gesperrte.
- **Beginn einer Zuweisung (#168, MX22):** Er zählt frühestens ab dem ersten festgehaltenen Stand des Moduls an der Schule,
  weil die Vorlage des Moduls niemand bestätigt. Spätere Änderungen setzen ihn nicht neu: Gewinnt eine Rolle dabei ein
  geschütztes Recht, bestätigt sie eine zweite Person (R15).
- **Meldungen des Planers (#144):** Was geplante Befehle protokollieren, auch für den Morgenbericht, steht wieder im
  Protokoll des Containers. Laravel verwarf es bisher.
- **Tabelle `settings` (#147):** Der Zeitplan von `eduksx/core` liest sie jede Minute, in Ident fehlte sie, und die
  Datenbank meldete es bei jedem Lauf. Migration `2026_12_23_020000`: nur eine neue, leere Tabelle.

- **Modulrollen streng (#12):** `ident:confirm` und die Bestätigung nehmen nur noch Rollen an, deren Modul im
  Modulverzeichnis angeschlossen ist und die im Steckbrief stehen; Modulschlüssel und Rolle müssen den Mustern von
  `oidc-claims.schema.json` folgen (keine stille Umwandlung in Kleinbuchstaben mehr). Die CHECK-Regeln in
  `module_roles` folgen denselben Mustern (Migration baut die Tabelle neu auf und bricht ab, wenn bestehende Zeilen
  die Regeln verletzen). Test prüft die Claims gegen das Schema.

## [0.2.0] – 2026-12-18

### Sicherheit

- **Wiederholschutz für signierte Rückrufe (#54, API-Standard B7):** Eine gültige `ZITADEL-Signature` gilt genau
  einmal. Die Wiederholung desselben Aufrufs wird mit 409 (`replayed_request`) abgewiesen. Gemerkt wird nur ein
  Prüfwert in der neuen Tabelle `signed_callbacks`, bis die Signatur ohnehin zu alt ist; abgelaufene Einträge
  räumt der nächste Aufruf weg. Keine Inhalte, keine Personendaten. Die Schreibweise der Kopfzeile ändert den Prüfwert
  nicht. Endet die Verarbeitung mit einem Serverfehler, darf derselbe Aufruf neu zugestellt werden.

### Doku

- **DSFA bzw. Vorabkontrolle geklärt (#42):** `docs/DATENSCHUTZ.md` hält fest, dass die DSFA nötig und die
  Vorabkontrolle voraussichtlich nötig ist (§ 10 IDG, § 24 IDV), mit Begründung, Unterlagen und Zuständigkeit
  (öffentliches Organ, vor dem Produktivbetrieb).
- `CLAUDE.md` mit Abschnitt «Arbeitsweise»: Grundsätze (Konzepte, Datenschutz, Bedienbarkeit, Geschwindigkeit,
  Wartbarkeit), Tokenkosten, Fragen und Entscheide als Kachel mit Empfehlung und «Eigener Text»
  (my-github-blueprint #176).

### Neu

- **Modul-Grundgerüst aus eduksx/core 0.8 (#24):** `phpstan.neon` (Stufe 8, Larastan), `.spectral.yaml`, Vorlagen
  `docs/DATENSCHUTZ-VERZEICHNIS.md`, `docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md` und `docs/NACHWEIS-ISMS.md` (für Ident
  vorausgefüllt, Rechtliches **OFFEN**). `composer ci:check` ruft neu `analyse` und `test:coverage` (Abdeckung ≥ 80 %)
  auf; die CI misst mit pcov. Konformitätstest nach der Modulvorlage; die Rollenprüfung folgt mit dem Rollenkonzept
  aus Core 0.9 (#29).
- **Datenklassen und Einstufung (#26):** Datenklassen aller Spalten von Ident (DB-Standard B2), Steckbrief mit
  `classification` = `confidential`.
- **OpenAPI-Vertrag (#27):** `openapi/ident-v1.json` beschreibt die drei Zitadel-Routen (`claims`, `edulog-intent`,
  `events`) mit Signatur, Fehlerantworten (`application/problem+json`) und Beispielen; Spectral mit dem Regelsatz
  `eduksx` aus eduksx/core ohne Warnungen.

### Behoben

- **Warnungen in «Tests mit PostgreSQL» (#55):** Der Schritt ruft PHPUnit direkt auf (`--fail-on-warning`). Unter
  `artisan test` zeigte Collision bis 8.9.6 jede unterdrückte PHP-Warnung an, hier das `@file_get_contents` von
  phpdotenv auf die in der CI fehlende `.env`; ein Fehler im Code von Ident war es nicht.
- **Personendaten im Protokoll (#28):** Alle Dateikanäle, `stderr`, `syslog` und `errorlog` schreiben über
  `UseEduksxFormat` JSON und maskieren E-Mail, Telefonnummer und IBAN.
- **Leerer oder ungültiger Body beim Edulog-Intent (#25):** antwortet mit 400 `invalid_body` statt mit einem
  Serverfehler.
- **Claims ohne Organisation (#25):** Zugehörigkeiten ohne vorhandene Organisation erscheinen nicht mehr im Token.

### Geändert

- **`eduksx/core` kommt von Packagist (EduKSX-Core #166):** `composer.json` bezieht das Paket nicht mehr über eine Git-Quelle;
  der Eintrag `repositories` entfällt, `composer.lock` ist nachgeführt. Version unverändert (0.8.0).
- **eduksx/core 0.8 (#24, #30):** von 0.1.1 auf ^0.8; `ProblemException` kommt neu aus `EduKSX\Core\Problem`.
- **Laravel mindestens 13.46 (#31):** `laravel/framework` auf `^13.46` angehoben. Die fehlerhaften Packagist-Warnungen
  aus Core #138 sperren `composer update` nicht mehr; Ausnahmen in `composer.json` sind darum nicht nötig.

## [0.1.0] – 2026-12-16

### Geändert

- **GitHub-Blueprint 0.12.0 (#39):** Workflows und Skripte nachgeführt (u. a. Konformität, Einstellungen anwenden,
  Blueprint aktualisieren, Status beim Schliessen, gemergte Branches aufräumen); neue Werte in `.github/blueprint.toml`
  (Topics, Datenschutz, Umgebungen, Renovate, Marke `eduksx`); `docs/DATENSCHUTZ.md`, `docs/LIZENZEN.md` und
  `docs/UNTERSTUETZEN.md` neu. Die Renovate-Konfiguration liegt jetzt als `renovate.json` im Wurzelordner (Inhalt
  unverändert), `dependabot.yml` nimmt `eduksx/core` aus. Links auf `EduKSX-Ident` korrigiert, `setup-php` in `tests.yml` auf
  einen Commit-SHA gepinnt.
- **Stack (#17):** PHP 8.5, CI mit PostgreSQL 18 (EduKSX-Architektur KONZEPT-STACK ST2).
- Doku: README, CONTRIBUTING und PROJEKTSTAND nennen PHP 8.5 (#34).

### Behoben

- **Renovate schlägt Core-Updates vor (#39):** `renovate.json` erkennt `eduksx/core` jetzt über `matchDepNames`. Bei
  einer vcs-Quelle ist der Paketname die Git-Adresse, darum blieb Core bisher wie alle anderen Pakete ausgeschaltet.
  Zusätzlich war Renovate im Mend-Portal auf «Silent» gestellt (keine PRs); das ist ausgeschaltet.

### Neu

- **Projekt-Icon (#39):** Person auf der Brücke zwischen Anmeldung und Modulen, Farben der Marke EduKSX
  (`docs/icon/eduksx-ident.svg`); Favicons (`favicon.svg`, `favicon.ico`, `apple-touch-icon.png`) in `public/`.
- **Core-Updates per Renovate (#32):** `renovate.json` lässt Renovate wöchentlich nach einer neuen Version von
  `eduksx/core` fragen und schlägt sie als Pull Request vor (Versionsangabe und composer.lock angepasst); übernommen
  wird erst mit dem Merge. Andere Pakete bleiben bei Dependabot. Der CI-Job `core-version` warnt, solange eine
  neuere Core-Version vorliegt (kein Abbruch). Im Composer-Eintrag für Core steht dafür `"name": "eduksx/core"`.
  Einrichten: Renovate-App (github.com/apps/renovate) nur für dieses Repository installieren.
- **Grundgerüst (#2):** Laravel 13 mit `eduksx/core` (Modulschlüssel `ident`, Fehler als problem+json, Konformitätstest).
- **Datenmodell (#3):** Organisationen mit Kürzeln, Konten (`issuer` + `subject`, Edulog-Kennung), Zugehörigkeiten mit Vorschlag und Bestätigung, Modulrollen; Befehle `ident:organization` und `ident:confirm`.
- **Claims für Zitadel (#4):** `eduksx_orgs` und `eduksx_roles` nur aus bestätigten Zugehörigkeiten; ohne Bestätigung leer.
- **Edulog für Login V2 (#5):** Abbildung der Attribute (Mehrfachwerte mit `##`), kein Konto für Lernende und unbekannte Rolle, Vorschläge über Name oder Kürzel der Institution; je Umgebung schaltbar.
- **Ereignisse aus Zitadel (#6):** Signatur und Zeitstempel geprüft; `user.removed` löscht Konto und Zugehörigkeiten.
