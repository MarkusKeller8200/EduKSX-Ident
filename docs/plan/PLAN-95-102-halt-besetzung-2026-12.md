<!-- Abgelegt am 20.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Ident #95 und #102 – Recht für den Halt und Besetzung einer Modulrolle

Stand 18.12.2026. Grundlage: KONZEPT-ROLLEN §8a (RO11, HI2, HI4, HI5, HI12) und §8c (RO15, EA1, EA5–EA8),
Ident #36 T1–T4 (PR 104, gemergt). Meilenstein 0.4.0. Gegenstück im Core: Core #339 (Schulpräsidium mit Ident) und
#320 (Halt mit Ident), Thread «Halt mit Ident und Folgepunkte im Core bauen».

## Befunde

- Ident kennt zu Konten nur `issuer`, `subject` und die Edulog-Kennung, keine Namen und keine E-Mail-Adressen, und hat
  keinen Mailversand und keine Oberfläche (E55). Eine «Meldung an Personen» braucht deshalb einen Weg (Entscheid K1).
- Das Recht `access.audit.hold` kommt nur über die feste Vorlage des Core (`AccessAdministration`) an
  `governance.data_protection_officer` und `governance.security_officer`. Im Modulmanifest ist es unzulässig
  (Schema ressource.aktion). «Wer hat das Recht» = Konten mit wirksamer Zuweisung einer dieser Funktionsrollen.
- `*.restrict_processing` hängt an Modulrollen aus dem Manifest (ab Werk `governance.subject_access`, Core E84 f).
- Die Zuordnung der Schule (T6) gibt es noch nicht. EA7 «Zuordnung geändert» erfasst vorerst nur eine neue
  Freigabe des Manifests durch den Betrieb.
- Der Verlauf des Sperrstands wird nach 6 Minuten bereinigt; er taugt nicht für «Entzug in den letzten 30 Tagen».

## Umsetzung

| Nr. | Punkt | Inhalt | Status |
|---|---|---|---|
| P1 | Schnittstelle Besetzung (#102) | `POST /api/v1/access/staffing`, Scope `ident:access.staffing` (Name abgestimmt mit dem Core-Thread), Modul nur aus dem Dienst-Token, Instanz muss für die Organisation eingetragen sein (sonst 404 wie access/state). Anfrage: `organization_id`, genau eines von `roles` (1–20 Modulrollen des eigenen Moduls mit `*.restrict_processing` laut freigegebenem Manifest, C1) oder `rights` (nur `access.audit.hold`: Funktionsrollen der Core-Vorlage, für Core HI6), `nonce` (16–64 Zeichen). Antwort: `organization_id`, `module`, `nonce`, `level` (`none`, `one`, `many`), `withdrawn_30d` (bool), `generated_at`; `Cache-Control: no-store`. POST, damit nichts zwischengespeichert wird | Im Test |
| P2 | Zählung | Konten mit wirksamer Zuweisung (genehmigt, nicht gesperrt, gültig), deren Funktionsrolle über das freigegebene Manifest eine der Modulrollen gibt; ohne Konten mit Sperre aus Zitadel (`account_locks`); Konten nur gezählt, nie ausgegeben | Im Test |
| P3 | Entzug in 30 Tagen (EA7) | Neue Tabelle `module_role_losses` (Organisation, Modul, Modulrolle, Zeitpunkt), **ohne Konto**. Geschrieben bei Sperre und Entzug einer Zuweisung, Sperre und Löschung eines Kontos, Ende der Zugehörigkeit, neuer Manifest-Freigabe, die einer Funktionsrolle eine Modulrolle wegnimmt. Abgelaufene Zuweisungen (`valid_until` in den letzten 30 Tagen) zählen zur Abfragezeit mit. Bereinigung nach 30 Tagen im Planer | Im Test |
| P4 | Protokoll und Begrenzung (EA8) | Sicherheitsprotokoll `ident.access_staffing` mit Modul und Organisation, Kategorie mit Frist 12 Monate; keine Rollen, keine Stufe, kein Einmalwert. Begrenzung je Instanz (Vorschlag 30 je Minute) | Im Test |
| P5 | Anzeige bestehender Berechtigter (HI4) | `ident:assign request` und `approve` für eine Rolle mit `access.audit.hold` oder `*.restrict_processing`: Ausgabe der Konto-IDs, die das Recht in der Organisation schon haben (nur für die Betreiberperson, die den Auftrag ausführt), dazu der Hinweis, dass die genehmigende Stelle bestätigt, dass es eine andere Person ist. Audit ohne diese Liste | Im Test |
| P6 | Selbstgenehmigung (EA1, EA5) | Genehmigen ist nie durch das begünstigte Konto möglich (heute schon über `grantProblems`), ausdrücklich auch für `board.president`; Vergabe `board.president` gilt als privilegiert (zweite Person) | Im Test |
| P7 | Mindestbesetzung (HI5) | Haben in einer Organisation weniger als zwei Konten `access.audit.hold`, entsteht ein Hinweis nur mit der Anzahl (0 oder 1). Weg nach K1 | Im Test |
| P8 | Meldung bei Vergabe und Entzug (HI12, EA1) | Jede wirksame Vergabe und jeder Entzug einer Rolle mit Halt- oder Einschränkungsrecht ergibt eine Meldung an die übrigen Berechtigten und das Schulpräsidium, nur mit Zuweisungs-ID bzw. Konto-ID und Rolle. Weg nach K1 | Im Test |
| P9 | Doku | DSFA (I8, neues Restrisiko EA8: Zeitpunkt der Abfrage, Stufe «eine» an kleinen Schulen; HI4: zwei Konten einer Person), Verzeichnis, DATENSCHUTZ §2, BETRIEB §13, OpenAPI | Im Test |
| P10 | Architektur | KONZEPT-IDENT IA8 (Pfad, Scope, Protokoll, Begrenzung) und `spec/v2/access-occupancy.schema.json` (Anfrage und Antwort), damit der Core (#339) denselben Vertrag nutzt | Im Test |

## Entscheid K1: Weg der Meldungen (HI5, HI12, EA1)

| Variante | Inhalt | Bewertung |
|---|---|---|
| V1 Betrieb meldet schriftlich (Empfehlung) | Ident schreibt einen Meldeauftrag (Organisation, Art, Anzahl bzw. Zuweisungs-ID und Rolle, Empfänger als Funktionen) in eine Tabelle; der Befehl `ident:notice list/done` zeigt offene Meldungen; der Morgenbericht nennt offene und die Mindestbesetzung (Stufe error). Der Betrieb meldet der Schule schriftlich über den Kanal des Auftrags. Wiederholung bei Mindestbesetzung alle 30 Tage, solange sie besteht | Passt zur Phase «nur Betreiberbefehle» (HI12): Ident braucht keine Adressen und keine Namen; Kosten klein. Nachteil: Meldung hängt am Betrieb |
| V2 Ereignis an die Module | Ident sendet `ident.access.notice` an die Module der Organisation, der Core zeigt es den Rollen in seiner Oberfläche | Technisch näher an «Ident meldet», braucht aber ein neues Ereignis im Schema, Arbeit im Core und ein Modul, das die Empfänger anzeigt; Empfänger sehen es nur, wenn sie sich anmelden |
| V3 E-Mail aus Ident | Ident holt die Adressen aus Zitadel und versendet selbst | Neue Personendaten und ein Mailversand in Ident; widerspricht der Datenminimierung |

## Datenschutz (privacy-reviewer zum Plan, 18.12.2026): «mit Auflagen», Empfehlung K1 = V1

| Nr. | Auflage | Status |
|---|---|---|
| C1 | `roles` nur mit `*.restrict_processing` laut freigegebenem Manifest, sonst 422 | Im Test |
| C2 | `withdrawn_30d` 30 Tage lang immer true nach Einführung und nach Zurückspielen einer Sicherung | Im Test |
| C3 | Verlust auch, wenn eine neue Manifest-Fassung einer Modulrolle das Recht selbst wegnimmt; je Modul und Organisation | Im Test |
| C4 | Auch abgewiesene Abfragen (404/422/429) protokollieren, ohne Rollen, Einmalwert, Inhalt; Zweck der 12 Monate festhalten | Im Test |
| C5 | Liste der Berechtigten: wirksam, gesperrt, beantragt; in beide Richtungen auch für `board.president` | Im Test |
| C6 | Konto-IDs nur im Terminal; `approve` verlangt Referenz der schriftlichen Bestätigung «andere Person»; Audit nur Referenz und Anzahl | Im Test |
| C7 | Meldung nachweislich an das Schulpräsidium, nie nur an die auftraggebende Stelle; Kontaktliste in Verzeichnis und Vertrag Teil E | Im Test |
| C8 | `notice done` nur mit Versandreferenz und Kürzel, Sicherheitsprotokoll; offene Meldungen im Morgenbericht | Im Test |
| C9 | Frist Meldeaufträge 30 Tage nach erledigt; Kennung bei Kontolöschung entfernen | Im Test |
| C10 | Schema mit additionalProperties false, `level` als Aufzählung, keine Anzahl | Im Test |
| C11 | DSFA: Restrisiken EA8, HI4, V1 unterdrückbar, Betreiber sieht Konto-IDs, Halt verlängert 12 Monate | Im Test |
| H | Begrenzung auch je Organisation (z. B. 10 je Stunde); Mindestbesetzung nur, wo ein Modul mit Halt eingesetzt ist; Verlustzeitpunkt auf den Tag runden | Offen |


## Stand 18.12.2026 ~22:20 Zürich

- Ident PR 107 (Entwurf): P1–P9 und C1–C11 umgesetzt, Reviews (reviewer, privacy-reviewer «unbedenklich mit Auflagen») eingearbeitet. Offen: `--confirmation` nur im Befehl (für die spätere Oberfläche in den Dienst verlegen), Mindestbesetzung grob je Organisation mit Modulinstanz. Status Im Test.
- 18.12.2026 23:11 Zürich: Kachel K1 Markus «Betrieb meldet schriftlich» (V1, umgesetzt). Architektur PR 276 gemergt (90da0fd). Status K1: Erledigt.

---

# Prüfung gegen den Stand der Repos (20.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

Stand: 20.12.2026, `origin/main`. Ident PR 107 gemergt (b4d189f), Architektur PR 276 gemergt (90da0fd, KONZEPT-IDENT IA8),
Core PR 378 gemergt (0d44fff, Client im Core). Issues #95 und #102 abgehakt und geschlossen (20.12.2026). Ein Aufruf
eines Moduls über den Core-Client gegen Ident auf test hat noch nicht stattgefunden.

**Einstufung: Plan** (Umsetzungsplan mit Auflagen C1–C11). Konzept: Architektur KONZEPT-IDENT IA8, KONZEPT-ROLLEN §8a, §8c.

| Nr | Punkt | Status heute | Beleg |
|---|---|---|---|
| P1 | Schnittstelle Besetzung | 🟢 Erledigt | `AccessStaffingController.php`, `routes/api.php`, OpenAPI `accessStaffing` |
| P2 | Zählung | 🟢 Erledigt | `app/Access/Staffing.php` (`forRoles`, `forHold`, `candidates`) |
| P3 | Entzug in 30 Tagen | 🟢 Erledigt | Tabelle heisst `access_losses` (nicht `module_role_losses`), nur Tag; Bereinigung in `ident:assign prune` |
| P4 | Protokoll und Begrenzung | 🟢 Erledigt | Sicherheitsprotokoll `ident.access_staffing` (365 Tage), Begrenzung je Instanz und je Instanz und Organisation |
| P5 | Anzeige bestehender Berechtigter | 🟢 Erledigt | `ManageAssignments::showHolders`, `RoleAssignments::holders` |
| P6 | Selbstgenehmigung | 🟢 Erledigt | `RoleAssignments::PRESIDENT`, Test «president always needs a second person» |
| P7 | Mindestbesetzung | 🟢 Erledigt | `AccessNotices::checkMinimumStaffing`, `ident:notice check` |
| P8 | Meldung bei Vergabe und Entzug | 🟢 Erledigt | `AccessNotices::forAssignment`, auch Sperre, Löschung und Ablauf |
| P9 | Doku | 🟢 Erledigt | DSFA I8, I17; Verzeichnis; DATENSCHUTZ §2; BETRIEB §14 (nicht §13); OpenAPI |
| P10 | Architektur | 🟢 Erledigt | Schemas heissen `spec/v2/access-staffing[-request]` (nicht `access-occupancy`) |
| K1 | Weg der Meldungen | 🟢 Erledigt | Entscheid 18.12.2026: V1, Betrieb meldet schriftlich |
| C1–C11 | Auflagen Datenschutz | 🟢 Erledigt | privacy-reviewer zum Code «unbedenklich mit Auflagen», eingearbeitet (PR 107) |
| H | Hinweise | 🟢 Erledigt | Begrenzung je Instanz und Organisation 10/Stunde; Tag statt Zeitpunkt. Mindestbesetzung gilt grob je Organisation mit Modulinstanz |

## Offen oder unklar

| Punkt | Status |
|---|---|
| Aufruf eines Moduls über den Core-Client gegen Ident auf test | Offen |
| `--confirmation` nur im Befehl; für eine spätere Oberfläche in den Dienst verlegen | Offen |
| Mindestbesetzung nur dort, wo ein Modul mit Halt eingesetzt ist (heute: jede Organisation mit Modulinstanz) | Offen |
