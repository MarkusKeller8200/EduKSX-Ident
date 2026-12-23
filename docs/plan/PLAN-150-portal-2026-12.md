# Plan: Portal für Schulen und Betrieb (#150, #151, #152, #186–#190)

Stand 23.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-IDENT.md` §3b (VS1–VS16, EL1–EL13, SL1–SL3),
`docs/KONZEPT-ANMELDUNG.md` §3 und §4c, Rollenkonzept im Core (R15, E27, E39). Freigabe: Auftrag vom 23.12.2026
(«Baue nach eigenem Ermessen eine komplette Verwaltung für Ident»), Fragen gesammelt statt einzeln gestellt. Ab Werk ist
das Portal aus (`IDENT_PORTAL_ENABLED`) und je Schule zusätzlich gesperrt, bis der Betrieb es freischaltet (VS16).

## Was gebaut ist

| Nr. | Teil | Inhalt | Status |
| --- | --- | --- | --- |
| P1 | Anmeldung und Sitzung | Anmeldung über den Anbieter mit PKCE, Sitzung nur unter `/portal`, verschlüsselt, ohne IP-Adresse; 30 Minuten Leerlauf, höchstens 12 Stunden; eine Schule je Sitzung; Verwaltung nur mit Passkey, Änderungen nur mit Bestätigung der letzten 10 Minuten | Im Test |
| P2 | Rechte | Nur die Vorlage `access.*` des Core aus wirksamen Zuweisungen für die ganze Organisation, bei jeder Anfrage neu gelesen; eigene Rollen erben keine Verwaltungsrechte; das eigene Konto ändert immer jemand anderes | Im Test |
| P3 | Personen | Liste mit Suche und Filter, Vorschläge bestätigen, ablehnen, Zugehörigkeit entziehen und wieder aufnehmen; Adresse nur bei gleichen Namen | Im Test |
| P4 | Rollen | Vergeben, beantragen, genehmigen, aussetzen, entziehen, überprüfen; Beginn und letzter Tag; Rückfrage bei Rollen für Externe | Im Test |
| P5 | Rollenimport (#186) | CSV aus Excel mit freier Zuordnung der Spalten, Vorschau je Zeile, dann Übernahme; die Datei bleibt im Browser | Im Test |
| P6 | Eigene Rollen und Zuordnung je Modul (#187) | Erstellen, umbenennen, archivieren, Liste einlesen; Entwurf mit Wirkung, Veröffentlichung oder zweite Person | Im Test |
| P7 | Einladungen (#152) | Link je Person, einmal sichtbar, 14 Tage gültig, höchstens 50 in 24 Stunden je Schule; Annahme mit Datenschutzhinweis vor der Anmeldung | Im Test |
| P8 | Sicherheitsprotokoll und Handlungen des Betriebs (#189) | Einträge in Worten mit Filter; was der Betrieb bei der Schule tut, sieht die Schule auch ohne das Recht auf das Protokoll | Im Test |
| P9 | Betreiberbereich (#188) | Schulen, Schreibweisen, Freischaltung, erste Admin-Person, Module freigeben, Plattformrollen, Konto suchen, Angaben zur Betreiberin | Im Test |
| P10 | Pflichtseiten (#190) | Impressum, Datenschutz, Barrierefreiheit, Hilfe, Neuerungen, Inhaltsübersicht, Fehlerseiten | Im Test |
| P11 | Konten nach abgelehntem Vorschlag | In Ident nach 30 Tagen gelöscht (`ident:accounts prune-unlinked`), wenn keine Zugehörigkeit, Zuweisung oder Plattformrolle besteht; beim Anmeldedienst löschen: #194 | Im Test |
| P12 | Mails (#192) | Einladungen und Mitteilungen über SMTP mit TLS, ab Werk aus; der Link liegt nie in einer Warteschlange oder einem Protokoll. Offen: Vertrag und Absender (EL12), Sammelversand über 50 mit zweiter Person (SL3) | In Arbeit |
| P14 | Zweite Admin-Person (#188) | Kann an der Schule niemand sonst genehmigen, bestätigt die vorgesetzte Stelle mit Link und Code wie bei der ersten (E26, E54); der Betrieb vermittelt nur | Im Test |
| P15 | Alte Admin-Rollen (#103) | Bericht `ident:assign admins`; bei Schulen mit Portal führt allein die Zuweisung | Im Test |
| P13 | Erprobung mit Zitadel auf test | #191; Voraussetzung ist die Anwendung «Portal» in Zitadel | Offen |

## Datenschutzprüfung der Umsetzung (23.12.2026)

Unabhängige Prüfung am Programmcode, Urteil «nicht freigeben» bis zu den Auflagen 1–3; danach umgesetzt. Die Nachprüfung
setzt den Status auf Erledigt.

| Nr. | Schwere | Auflage | Umsetzung | Status |
| --- | --- | --- | --- | --- |
| A1 | blockierend | Abgelaufene Admin-Rolle bleibt im Token | Abgleich alle fünf Minuten (`ident:assign prune`) für Beginn, Ablauf und Sperre | Im Test |
| A2 | blockierend | Einladungen gelten nach dem Sperren des Portals weiter | Kein Einlösen und kein Annehmen; beim Sperren enden offene Einladungen, Adressen gelöscht | Im Test |
| A3 | blockierend | Datenschutzhinweis erst nach der Anmeldung | Hinweis mit Fassung vor der Anmeldung; geänderte Fassung ist neu zu bestätigen; Fassung im Protokoll | Im Test |
| A4 | vor dem Echtbetrieb | Weitergegebener Link nicht erkennbar | Merkmal «gleich, nicht bestätigt, anders» beim Bestätigen, ohne die Adresse zu zeigen | Im Test |
| A5 | vor dem Echtbetrieb | Konten ohne Zugehörigkeit bleiben | P11; Konten nach einer entzogenen Zugehörigkeit und beim Anmeldedienst: #194 | In Arbeit |
| A6 | vor dem Echtbetrieb | Betrieb macht sich selbst zur ersten Admin-Person | Eigenes Konto nicht wählbar; Link und Code von zwei Betreiberpersonen, sobald es zwei gibt | Im Test |
| A7 | vor dem Echtbetrieb | Betrieb liest Mitgliederlisten ohne Protokoll | Namen nur, solange keine Admin-Person wirksam ist, mit Eintrag bei der Schule | Im Test |
| A8 | vor dem Echtbetrieb | Verlauf nach Ablauf der Sitzung lesbar | Verlauf wird bei Ablauf, Abmeldung und neuer Anmeldung geleert; im Browser geprüft | Im Test |
| A9 | Hinweis | `IDENT_PORTAL_TRUST_VERIFIED_EMAIL` gilt für alle Anbieter | Ab Werk aus; gesperrte einladende Konten bestätigen nichts; Festlegung je Anbieterart vor dem Einschalten | Offen |
| A10 | Hinweis | Fristen und Lücken im Protokoll | Freischaltung und Ablehnung 5 Jahre, jede abgewiesene Importzeile einzeln; Lesezugriffe auf Personen werden nicht protokolliert (Entscheid 6) | Im Test |
| A11 | Hinweis | Text nach dem Ablehnen ungenau | Text nennt das Konto beim Anmeldedienst | Im Test |

## Zweite Prüfung (23.12.2026, abends)

Fachliche Prüfung des ganzen Portals: 14 Mängel, alle behoben (Datumsfelder, Fortsetzung befristeter Rollen, behaltene Links,
Meldungen auf Deutsch und weitere). Danach unabhängige Prüfung von P12, P14 und P15 mit 13 Befunden:

| Nr. | Schwere | Auflage | Umsetzung | Status |
| --- | --- | --- | --- | --- |
| B1 | blockierend | `ident:confirm` machte einen Edulog-Vorschlag auch bei Schulen mit Portal zum Admin | Dort immer Mitglied, ausser die Zuweisung besteht | Im Test |
| B2 | vor dem Echtbetrieb | Zweitkonto unter fremdem Namen nicht erkennbar | Adresse, Weg der Anmeldung und Merkmal zur Adresse beim Entscheid | Im Test |
| B3 | vor dem Echtbetrieb | Eine Betreiberperson kann `org_admin` allein einsetzen | Genehmigen nur mit Recht; eigenes Konto auch auf der Befehlszeile gesperrt; Link und Code von zwei Betreiberpersonen, sobald es zwei gibt | Im Test |
| B4 | vor dem Echtbetrieb | Schulpräsidium könnte sich selbst bestätigen | Warnung im Betreiberbereich und beim Entscheid | Im Test |
| B5 | vor dem Echtbetrieb | Antrag eines gesperrten Kontos blieb bestätigbar | Beantragende Person muss beim Entscheid noch befugt sein | Im Test |
| B6 | vor dem Echtbetrieb | Gesperrte einzige Admin-Person führte in eine Sackgasse | Gesperrte Konten zählen nicht; Weg zur Erstbesetzung offen | Im Test |
| B7 | vor dem Echtbetrieb | Zurückgezogener Link erschien nach neuer Einladung wieder | Vergleich über die Einladung statt über die Adresse | Im Test |
| B8 | vor dem Echtbetrieb | Mails fehlten in Verzeichnis und Betriebsanleitung | Ergänzt | Im Test |
| B9 | Hinweis | Abgelaufener oder künftiger Antrag als wirksam gemeldet | Abgelaufene abgewiesen; Gültigkeit beim Entscheid sichtbar | Im Test |
| B10 | Hinweis | Eine abgewiesene Adresse hielt den ganzen Versand auf | Nur bei nicht erreichbarem Server Schluss, höchstens 20 Sekunden | Im Test |
| B11 | Hinweis | Bestätigung der vorgesetzten Stelle auf der Personenseite nicht sichtbar | «genehmigt von der vorgesetzten Stelle» | Im Test |
| B12 | Hinweis | Name bei offener Bestätigung ohne Eintrag im Protokoll | Jede Ansicht mit Namen protokolliert | Im Test |
| B13 | Hinweis | Lokales Sendmail galt als Versandweg | Nur SMTP mit TLS | Im Test |

## Dritte Prüfung (23.12.2026, nachts)

| Nr. | Schwere | Mangel | Umsetzung | Status |
| --- | --- | --- | --- | --- |
| C1 | blockierend | Eine Schule ohne Edulog kam nie zu ihrer ersten Person, eine Betreiberperson ohne Edulog nie zu einem Konto | Einladung und Bestätigung der ersten Person im Betreiberbereich, `ident:accounts add` | Im Test |
| C2 | Hinweis | Zwei Admin-Personen konnten sich gleichzeitig gegenseitig entziehen | Beide Zugehörigkeiten gesperrt und Recht danach nochmals geprüft; auf PostgreSQL 25-mal gleichzeitig versucht, immer gelang nur einer der beiden Entzüge | Im Test |
| C3 | Hinweis | Entwurf bot «Veröffentlichen» an, obwohl eine Genehmigung nötig ist | Vermerk aus dem Speichern zählt mit | Im Test |
| C4 | Hinweis | Abgelaufene Einladung sperrte ihre Adresse; Ablehnen meldete Erfolg, obwohl nichts mehr offen war | Abgelaufene enden vor einer neuen; ehrliche Meldung | Im Test |
| C5 | Hinweis | Ein geöffneter Einladungslink blockierte die gewöhnliche Anmeldung | «Später entscheiden» | Im Test |
| C6 | Hinweis | Adressen in Mails kamen aus den Kopfzeilen der Anfrage | Immer aus `APP_URL` | Im Test |

Danach eine weitere Prüfung der neuen Teile, ohne blockierenden Befund:

| Nr. | Schwere | Mangel | Umsetzung | Status |
| --- | --- | --- | --- | --- |
| D1 | vor dem Echtbetrieb | Fehlerdatei des Rollenimports verlor ungültige Zeiträume; ein zweiter Import hätte die Rolle unbefristet vergeben | Angaben bleiben, wie sie in der Datei stehen | Im Test |
| D2 | Hinweis | Einladung und Bestätigung durch den Betrieb nur 1 Jahr im Protokoll | 5 Jahre wie die Entscheide der Schule | Im Test |
| D3 | Hinweis | Verklemmung in der Datenbank bei gleichzeitigen Schritten ergab eine Fehlerseite | Meldung «Bitte wiederholen», nichts halb gespeichert | Im Test |
| D4 | Hinweis | Eingabefehler und neuer Link standen ausserhalb des sichtbaren Bereichs | Seite rollt dorthin, Fehler auch am Feld | Im Test |
| D5 | Hinweis | Eigene Rollen zeigten «unbefristet», obwohl ihre Grundrolle ein Enddatum verlangt | Pflicht von der Grundrolle übernommen | Im Test |
| D6 | Hinweis | Vorschau des Imports prüft Zeilen nicht gegeneinander; beim Übernehmen kommt eine Meldung je Zeile | So belassen: Eine Prüfung im Ganzen würde andere Schritte der Schule sekundenlang aufhalten | Offen |
| D7 | Hinweis | Betrieb konnte vor der Freischaltung bestätigen (VS16) | Erst nach dem Freischalten | Im Test |

## Befunde zur Umsetzung der Entscheide

Unabhängige Prüfung am 23.12.2026, kein blockierender Befund.

| Nr. | Schwere | Mangel | Umsetzung | Status |
| --- | --- | --- | --- | --- |
| E1 | vor dem Echtbetrieb | Moduladresse aus dem Portal ohne Kontrolle, Tippfehler nicht korrigierbar | `issue-key` zeigt die Adresse, fragt nach und lädt den Steckbrief neu; Adresse im Protokoll und bis dahin berichtigbar | Im Test |
| E2 | vor dem Echtbetrieb | Zweitkonto beim Genehmigen nicht erkennbar | Adresse, Anmeldeweg, Konto-ID und Auftrag beim Antrag | Im Test |
| E3 | vor dem Echtbetrieb | Verfallene Anträge blieben offen und hielten Konten fest | Täglich beendet, mit Eintrag im Protokoll | Im Test |
| E4 | vor dem Echtbetrieb | Nach dem Entzug der zweiten Person ging Link und Code wieder aus einer Hand | Entzogene zählen 30 Tage mit; zwei Personen auf dem Server (BETRIEB §16b) | Im Test |
| E5 | vor dem Echtbetrieb | Zusage zum Kürzel ging zu weit | Regel und Grenzen in BETRIEB §16b | Im Test |
| E6 | Hinweis | Gesperrte oder fehlende Konten zählten als zweite Person | Zählen nicht mehr | Im Test |

## Entscheide

Von der verantwortlichen Person am 23.12.2026 anhand der Fragenliste getroffen. Der Status sagt, wie weit die Umsetzung ist.

| Nr. | Frage | Entscheid | Status |
| --- | --- | --- | --- |
| 1 | Eigene Verwaltungsseiten in Ident statt des gemeinsamen Bausteins (VS2, E55) | Ja, später umstellen (#193) | Erledigt 🟢 |
| 2 | Zuordnung je Modul ändern und Protokoll lesen | Wie gebaut: eigene Rollen dafür, Admin-Personen dürfen beides nicht | Erledigt 🟢 |
| 3 | Schule mit nur einer Admin-Person | Die vorgesetzte Stelle bestätigt die zweite; der Betrieb genehmigt nicht (E26) | Erledigt 🟢 |
| 4 | Link und Code für die Admin-Person aus zwei Händen | Ja, sobald es zwei Betreiberpersonen gibt; gilt auch für den Befehl | Im Test |
| 5 | Zugang zum Betreiberbereich | Im Portal, mit zweiter Person. Die ersten zwei stehen in `IDENT_PORTAL_OPERATORS` auf dem Server | Im Test |
| 6 | Lesezugriffe auf Personen im Protokoll der Schule | Nein, nur Änderungen | Erledigt 🟢 |
| 7 | Früher entstandene Admin-Rollen (#103) | Schulen bestätigen sie einzeln; Bericht `ident:assign admins` | Erledigt 🟢 |
| 8 | Mails (#192) | Einschalten, sobald der Vertrag mit dem Mailanbieter steht | Offen |
| 9 | Einladungen je Tag (#192) | 50; mehr mit zweiter Person, zusammen mit dem Sammelversand | Offen |
| 10 | Bestätigter Adresse des Anbieters trauen (EL6) | Nein, bis der Anbieter geprüft ist | Erledigt 🟢 |
| 11 | Konten beim Anmeldedienst löschen (#194) | Frist nach Klärung mit den Modulen | Offen |
| 12 | Personen in Import und Suche auch über den Namen finden | Ja, nur innerhalb der eigenen Schule | Erledigt 🟢 |
| 13 | Module anschliessen | Im Portal erfassen; Schlüssel nur mit Befehl, nie im Browser | Im Test |
| 14 | Unbenutzte Dateien `resources/css/app.css` und `resources/js/app.js` | Gelöscht | Erledigt 🟢 |
| 15 | Erste Person einer Schule ohne Edulog | Der Betrieb lädt sie im Auftrag der Schule ein; die Admin-Rolle bestätigt die Schule (E54) | Erledigt 🟢 |
