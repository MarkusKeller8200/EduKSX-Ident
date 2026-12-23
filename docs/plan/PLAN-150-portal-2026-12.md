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
| P12 | Versand der Einladungen und Sammelversand mit zweiter Person | Ident verschickt noch keine Mails (#192) | Offen |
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
| A6 | vor dem Echtbetrieb | Betrieb macht sich selbst zur ersten Admin-Person | Eigenes Konto nicht wählbar; Link und Code durch zwei Personen: Entscheid offen | In Arbeit |
| A7 | vor dem Echtbetrieb | Betrieb liest Mitgliederlisten ohne Protokoll | Namen nur, solange keine Admin-Person wirksam ist, mit Eintrag bei der Schule | Im Test |
| A8 | vor dem Echtbetrieb | Verlauf nach Ablauf der Sitzung lesbar | Verlauf wird bei Ablauf, Abmeldung und neuer Anmeldung geleert; im Browser geprüft | Im Test |
| A9 | Hinweis | `IDENT_PORTAL_TRUST_VERIFIED_EMAIL` gilt für alle Anbieter | Ab Werk aus; gesperrte einladende Konten bestätigen nichts; Festlegung je Anbieterart vor dem Einschalten | Offen |
| A10 | Hinweis | Fristen und Lücken im Protokoll | Freischaltung und Ablehnung 5 Jahre, jede abgewiesene Importzeile einzeln; Lesezugriffe auf Personen: Entscheid offen | In Arbeit |
| A11 | Hinweis | Text nach dem Ablehnen ungenau | Text nennt das Konto beim Anmeldedienst | Im Test |

## Getroffene Wahl

Zu bestätigen anhand der Fragenliste; jede Wahl lässt sich ändern.

| Frage | Wahl | Status |
| --- | --- | --- |
| Eigene Verwaltungsseiten in Ident statt des gemeinsamen Bausteins (VS2, E55) | Im Core und in der UI gibt es ihn noch nicht. Die Seiten sind so getrennt, dass er sie später ersetzt (#193) | Offen |
| Wer kommt in den Betreiberbereich? | Nur Konten aus `IDENT_PORTAL_OPERATORS` in der Umgebung, nie über das Portal änderbar | Offen |
| Organisations-Admin und `org_role` (#103) | Im Portal führt die Zuweisung `org_admin`; `org_role` folgt ihr. Über Befehle entstandene Admin-Rollen bleiben | Offen |
| Module anschliessen, Schlüssel wechseln | Bleibt auf der Befehlszeile: Der Schlüssel gehört nie in einen Browser | Offen |
| Betreiberschritte mit zweiter Person | Wie bei den Befehlen: Plattformrollen und neue geschützte Rechte brauchen zwei Betreiberpersonen | Offen |
