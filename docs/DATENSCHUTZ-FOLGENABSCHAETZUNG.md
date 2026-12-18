# Datenschutz-Folgenabschätzung – Modul `ident`

Vorlage aus EduKSX-Architektur ([Modulvorlage](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-MODULVORLAGE.md) 4.3) – kopieren als
`docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md` im Modul. Pflicht nach DB-Standard B10, wenn das Modul Daten der Klasse
«besonders schützenswert» bearbeitet oder Personendaten online für viele Personen zugänglich macht. Für Kunden im Kanton
Zürich gilt **zusätzlich** die Vorlage des Kantons; bei besonderen Risiken legt der Kunde das Vorhaben der bzw. dem
Datenschutzbeauftragten zur **Vorabkontrolle** vor. Arbeitshilfe, keine Rechtsberatung; nur erfundene Beispiele.

Stand: 2026-12-18 · Modulversion: 0.2.0 · Erstellt von: Claude (Entwurf, #68) · Geprüft durch Fachperson: **OFFEN** · Freigabe durch die verantwortliche Stelle: **OFFEN** · DSFA nötig, Vorabkontrolle voraussichtlich nötig (#42, [Entscheide](DATENSCHUTZ.md#entscheide)).

Die Bewertungen sind ein Vorschlag des Projekts und werden von einer Fachperson geprüft. Einreichen und rechtliche
Wertung bleiben beim öffentlichen Organ und bei der bzw. dem Datenschutzbeauftragten. Für die Vorabkontrolle ist Ident
zusammen mit dem Rollenmodell des Core als ein Paket vorbereitet:
[Unterlagen für die Vorabkontrolle](https://github.com/MarkusKeller8200/EduKSX-Core/blob/main/docs/vorabkontrolle/README.md)
(Formular, ISDS-Konzept, Fragen an die Datenschutzbeauftragte). Die Risiken dieser Abschätzung gehen dort in die
Gruppen A bis F ein (letzte Spalte in Abschnitt 3).

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. «Im Test» heisst: gebaut und in der Testphase, oder
als Entwurf zur Prüfung vorgelegt.

## 1. Vorhaben

- EduKSX-Ident ist die Brücke zwischen der Anmeldung (Zitadel, Edulog) und den Modulen der Plattform. Es führt Konten, Organisationen und bestätigte Zugehörigkeiten und liefert den Modulen Organisationen und Modulrollen im Token. Lernende werden heute abgewiesen; Ident macht keine eigene Anmeldung und speichert keine Passwörter.
- Verweis auf das [Verzeichnis der Bearbeitungen](DATENSCHUTZ-VERZEICHNIS.md) (Zwecke, Daten, Empfänger)
- Neu gegenüber der letzten Fassung: Betrieb mit zwei Instanzen der Brücke (#62), Risiken Verfügbarkeit und Kontoübernahme.

## 2. Notwendigkeit und Verhältnismässigkeit

| Frage | Antwort | Status |
|---|---|---|
| Ist jede Datenkategorie für den Zweck nötig? Was wurde weggelassen? | Aus Sicht des Projekts ja. Ident führt je Konto nur Kennung, Name, E-Mail-Adresse, Zugehörigkeiten und Rollen. Weggelassen: Passwörter und Anmeldedaten (bleiben beim Anmeldedienst) und Fachdaten. Meldungen an die Module tragen nur Kennungen und Rollen, keine Namen und keine E-Mail-Adressen. Protokolle führen Kennungen als Pseudonym (Prüfwert bzw. Konto-ID). Offen: Das Token nennt heute die Rollen aller Module, über alle Organisationen der Person zusammengeführt (Risiko I1) | Im Test, Token Offen (#36) |
| Gibt es eine mildere Lösung (weniger Daten, Pseudonyme, kürzere Fristen)? | Geprüft und verworfen: Rollen in jedem Modul einzeln führen (mehr Kopien derselben Personendaten, uneinheitlicher Entzug); einen Zwischenspeicher der Rollen für den Ausfall (veraltete Rechte, #62); automatische Zugehörigkeit ohne Bestätigung (falsche Zuordnung zu einer Schule). ZU PRÜFEN: ob Name und E-Mail-Adresse in Ident nötig sind oder die Anzeige aus dem Anmeldedienst genügt | Im Test, Prüfpunkt Offen |
| Wie lange werden die Daten aufbewahrt, und warum so lange? | Konto, Zugehörigkeiten und Rollen bis zur Löschung des Kontos beim Anmeldedienst, dann sofort gelöscht. Zugestellte Meldungen 7 Tage, übrige höchstens 30 Tage. Wiederholschutz rund 11 Minuten. Sicherheitsprotokoll der Betreiberbefehle 1 Jahr (nur Kennungen, bleibt nach der Kontolöschung bestehen). Anwendungsprotokolle 14 Tage. Konten, die über Edulog vorgeschlagen, aber nie mit einer Anmeldung verknüpft wurden, werden nach 30 Tagen gelöscht, mit Eintrag im Löschregister (Risiko I13, #81). Offen: Frist der Historie der Zugehörigkeiten; Aufbewahrung der Sicherungen | In Arbeit (Historie, Sicherungen), Im Test (I13) |
| Werden Daten Minderjähriger bearbeitet? Welche Schutzmassnahmen gelten? | Vorgesehen ist nein. Bei der Anmeldung über Edulog weist Ident Lernende und unbekannte Rollen ab. Ein Konto entsteht nur mit dem ersten Vorschlag einer Zugehörigkeit zu einer aufgenommenen Organisation; auf den übrigen Anmeldewegen legt Ident kein Konto an und speichert nichts (Zwischenlösung zu Risiko I14, #82; die Regel für Entra ID und Google klärt EduKSX-Architektur #242). Mit den Zuweisungen der Etappe 3 (#36) können Geltungsbereiche auf einzelne Lernende verweisen; dann wird diese Abschätzung nachgeführt (Abschnitt 5) | Im Test (Edulog, #82), Offen (Regel für weitere Anmeldewege, #63) |
| Ist die Bearbeitung für die Betroffenen durchschaubar? | Ein Modul kann die Module der angemeldeten Person abfragen (#64); eine eigene Oberfläche hat Ident nicht. Eine Auskunft über die eigenen Daten ist vorgesehen, aber noch nicht gebaut. Die Information der Mitarbeitenden ist Sache der Schule (Musterinformation im Core, #242) | Offen |

## 3. Risiken für die Betroffenen

Eintrittswahrscheinlichkeit (W) und Schwere (S) je Risiko: tief / mittel / hoch, bewertet ohne Massnahmen. Das
Restrisiko ist das angestrebte Restrisiko mit allen genannten Massnahmen; solange der Status «Offen» nennt, ist es
nicht erreicht. Die Spalte «Gruppe» verweist auf das Formular im Paket für die Vorabkontrolle.

| Nr. | Risiko | Betroffene | W | S | Massnahmen | Restrisiko | Gruppe | Status |
|---|---|---|---|---|---|---|---|---|
| I1 | Unbefugter Zugriff einer anderen Organisation | alle Konten | mittel | hoch | Mandantentrennung (DB B1), Test mit zwei Organisationen; das Token nennt nur Organisationen mit bestätigter Zugehörigkeit; die Meldung über geänderte Rollen geht nur an das betroffene Modul. Offen: Das Token nennt heute die Rollen aller Module und führt sie über alle Organisationen der Person je Modul zusammen, ohne Bezug zur Organisation. Ein Token je Modul und Organisation folgt mit dem Rollenmodell (Etappe 3, #36): Claim Version 2 nur mit Client-ID, angeforderter bzw. einziger Organisation und eingetragener Instanz, Test «nie ein zweites Modul, nie eine zweite Organisation»; Module ohne Manifest behalten bis zum Umstieg Version 1 | tief, heute mittel | A | Im Test (#36, Version 2), Offen (Version 1) |
| I2 | Falsche oder erschlichene Zugehörigkeit zu einer Schule | alle Konten, mittelbar die Betroffenen der Fachdaten | mittel | hoch | Zugehörigkeit gilt erst nach einer Bestätigung; Vorschläge aus Edulog sind nur Vorschläge; Historie, wer bestätigt und Rollen geändert hat (#13); ein Entzug wirkt beim nächsten Token (Annahme: höchstens 5 Minuten, Einstellung des Anmeldedienstes, auf test zu bestätigen; #11). Heute bestätigt nur der Plattformbetrieb mit einem Betreiberbefehl (protokolliert, #77); dabei bleibt eine aus Edulog vorgeschlagene Rolle erhalten. Die Bestätigung durch Organisations-Admins ohne Selbstbestätigung ist in den Regeln angelegt, hat aber noch keine Oberfläche (#38) | tief, heute mittel | A, C | Offen (#38) |
| I3 | Zugriff mit gestohlenem Konto | alle Konten | mittel | hoch | Anmeldung und zweiter Faktor beim Anmeldedienst, kurze Tokens (API C1); Ident führt keine Passwörter. Der Nachweis des zweiten Faktors für Administrationen steht aus (#63) | mittel | B | Offen (#63, Betrieb des Anmeldedienstes) |
| I4 | Kontoübernahme über die Metadaten `edulog_techid` | Lehrpersonen, Schulleitungen | tief | hoch | Ein gesetztes `subject` wird nie überschrieben, Konflikt wird abgewiesen und von der Administration geklärt (#62). ZU PRÜFEN (Status: Offen): wer die Metadaten in Zitadel setzen darf | tief | B | Im Test, Prüfpunkt Offen |
| I5 | Gefälschte oder wiederholte Aufrufe an die Brücke (jemand gibt sich als Anmeldedienst aus) | alle Konten | tief | hoch | Aufrufe signiert, je Ziel eigener Schlüssel; jede Signatur gilt nur einmal (#54) | tief | B | Im Test |
| I6 | Datenabfluss über Protokolle, Meldungen an die Module oder Exporte | alle Konten | mittel | mittel | Maskierung von Personendaten in Protokollen (API C7), Kennungen nur als Pseudonym (Prüfwert bzw. Konto-ID); Meldungen nur mit Kennungen, signiert, nur über verschlüsselte Verbindung, nur an angeschlossene Module und nur abonnierte Arten; Abrufe bei Modulen nur an geprüfte öffentliche Adressen (#8, #78) | tief | D | Im Test |
| I7 | Bekanntgabe an Dritte ohne Grundlage | alle Konten | tief | mittel | Module nur aus dem Modulregister (Positivliste); in Ereignissen nur pseudonyme Kennungen (Konto-ID, `sub`), keine Namen und keine E-Mail-Adressen (API B7, #87); Module verwerfen Ereignisse zu Personen, die sie nicht kennen (KONZEPT-PLATTFORM S4); Empfänger im [Verzeichnis](DATENSCHUTZ-VERZEICHNIS.md). Rechtsgrundlagen und Vertrag über das Bearbeiten im Auftrag fehlen noch; Vorlage mit Teil E (Halt) liegt vor (Architektur PR 267) | tief, bis dahin mittel | D | Offen (Rechtsgrundlagen, Vertrag) |
| I8 | Missbrauch der Betreiberbefehle (Zugehörigkeit bestätigen, entziehen, Rollen setzen ohne Auftrag) | alle Konten | tief | hoch | Ändernde Befehle verlangen das Kürzel der Betreiberperson und schreiben ins Sicherheitsprotokoll (verkettet, 1 Jahr, #77). Zuweisungen (#36): jeder Schritt mit Auftragsreferenz der Schule, Kürzel der Betreiberperson und den Konten, die beantragt bzw. genehmigt haben; zweite Person bei eigener oder sensibler Zuweisung und beim Recht für Halt bzw. eingeschränkte Bearbeitung. **Restrisiko:** Solange nur Betreiberbefehle bestehen, ist das Vier-Augen-Prinzip organisatorisch gesichert (die Betreiberperson führt beide Schritte aus); technisch erst mit der Oberfläche (Etappe 10). Halt- und Einschränkungsrecht und Schulpräsidium (#95): nur mit zweiter Person; beim Genehmigen Referenz der schriftlichen Bestätigung der Schule «andere Person» (`--confirmation`), übrige Berechtigte nur im Terminal (das Audit hält nur Referenz und Anzahl). Vergabe, Sperre, Entzug und fehlende Mindestbesetzung ergeben einen Meldeauftrag; der Betrieb meldet schriftlich an das Schulpräsidium und die übrigen Berechtigten und erledigt den Auftrag nur mit Versandreferenz und Kürzel (Sicherheitsprotokoll), offene nennt der Morgenbericht. **Restrisiken (#95):** Ein Meldeauftrag lässt sich durch den Betrieb unterdrücken (organisatorisch, bis eine Oberfläche die Meldung selbst zustellt); die Betreiberperson sieht beim Genehmigen die Konto-IDs der übrigen Berechtigten. Trennung der Plattformrollen folgt (T8). Ein Halt auf dem Sicherheitsprotokoll von Ident verlangt eine zweite Betreiberperson (#96); bis zu persönlichen, angemeldeten Betreiberkennungen mit zweitem Faktor ist das eine organisatorische Massnahme. Ein Halt verlängert die Aufbewahrung der gewählten Einträge bis zu seinem Ende (höchstens 5 Jahre) und 12 Monate danach; Zugriff darauf hat nur der Betrieb. Grundlage: § 5, § 7, § 8 IDG (aufbewahren, solange benötigt; Erforderlichkeit im Einzelfall), Klausel in der Vorlage Auftragsbearbeitung Teil E (HV1–HV15); eigener Anlass nur bei Sicherheitsvorfall der Plattform oder behördlicher Anordnung (DZ6); Vertrag und Prüfauftrag Frage 21 offen | mittel | E | Im Test (#77, #96, #36 T2, #95), Offen (T8) |
| I9 | Verlust oder Verfälschung der Konten und Rollen | alle Konten | tief | hoch | Historie der Änderungen (DB A7, #13); Sicherung und Wiederherstellungstest (DB C2) beim Betrieb | tief | F | Im Test (Historie), Offen (Sicherung) |
| I10 | Ausfall der Brücke: Anmeldung und Erneuern der Tokens unmöglich (Verfügbarkeit) | alle Nutzenden | mittel | mittel | Zwei Instanzen ohne Zwischenspeicher, Proxy prüft `/health`, Einspielen nacheinander; bei Totalausfall keine Anmeldung, Sperren wirken spätestens mit dem Tokenablauf (R18, R38); [BETRIEB.md](BETRIEB.md) (#62) | tief (Datenbank oder Host bleiben Einzelpunkte, Betrieb Z3) | F | In Arbeit |
| I11 | Betroffenenrechte lassen sich nicht erfüllen (Auskunft, Berichtigung, Löschung) | alle Konten | mittel | mittel | Löschung beim Anmeldedienst löscht Konto, Zugehörigkeiten und Rollen sofort; Bezug auf gelöschte Konten als Handelnde wird aus der Historie entfernt. Auskunft und Berichtigung sind noch nicht gebaut bzw. beschrieben; Frist der Historie offen; Audit `assignment.*` im Sicherheitsprotokoll nennt Konto-IDs und bleibt nach einer Kontolöschung bis zum Ablauf der Frist (1 Jahr, verkettet; #36) | mittel | F | Offen |
| I12 | Zusammenführen von Angaben aus Anmeldedienst und Edulog ergibt mehr, als für die Zuordnung nötig ist | Lehrpersonen, Verwaltung | tief | tief | Übernommen werden nur Kennung, Name, E-Mail-Adresse und die Angaben für den Vorschlag der Zugehörigkeit; über Edulog werden Lernende und unbekannte Rollen abgewiesen | tief | D | Im Test |
| I13 | Konten ohne Löschweg: Ein über Edulog vorgeschlagenes Konto, dessen Anmeldung nie abgeschlossen wurde, behält Name und E-Mail-Adresse, weil die Löschung an der Kennung des Anmeldedienstes hängt | Lehrpersonen, Verwaltung | mittel | tief | Unverknüpfte Konten werden nach 30 Tagen samt Vorschlägen gelöscht, mit Eintrag im Löschregister (`ident:accounts prune-unlinked`, täglich, #81) | tief | F | Im Test (#81) |
| I14 | Konten für Personen, die Ident nicht führen soll (zum Beispiel Lernende), entstehen auf Anmeldewegen ausserhalb von Edulog, weil dort keine Rolle geprüft wird | Lernende, weitere Personen | mittel | mittel | Ohne bestätigte Zugehörigkeit keine Organisation und keine Rolle im Token. Ein Konto entsteht nur mit dem ersten Vorschlag für eine aufgenommene Organisation (heute über Edulog mit Rollenprüfung); andere Anmeldewege legen kein Konto an (#82). Endgültige Regel für Entra ID und Google über EduKSX-Architektur #242 (mit #63) | tief | A, D | Im Test (#82) |
| I15 | Wiederbeleben gelöschter Personen, wenn eine ältere Sicherung der Datenbank zurückgespielt wird (Konten, Zugehörigkeiten und Rollen leben wieder auf, Module erhalten keine Löschung) | alle Konten | tief | hoch | Löschregister verschlüsselt ausserhalb der Datenbank (eigener Schlüssel, eigene Sicherung); Ident erkennt das Zurückspielen an Zähler und Wächterkennung, hält API, Zeitplan, Betreiberbefehle und Zustellung an (`/health` 503) und wendet das Register innert einer Minute an: Konten erneut gelöscht, Löschereignisse erneut an die Module, neue `state_id` für den Bestandsabgleich (#84). Restrisiken: Löschungen von Zugehörigkeiten und Rollen stehen nicht im Register (Ausgleich über den Bestandsabgleich, #92); ein Fehlalarm nach gescheitertem Commit hält Ident kurz an; ein defektes Register oder ein verlorener Schlüssel legt Ident still (Notfall N1/N3) | tief | F | Im Test (#84) |
| I16 | Ausforschen über den Bestandsabgleich: Eine Instanz probiert Kennungen durch und erfährt, ob eine Person bei Ident ein Konto hat (`unknown` gegenüber `removed`), auch wenn das Konto nur in fremden Organisationen besteht | Lehrpersonen, Verwaltung | tief | mittel | Nur mit Dienst-Token einer Instanz; Status nur für Organisationen der Instanz, fremde immer `removed` ohne Nachschlagen; Kennungen sind pseudonym und kommen aus dem Token von Ident; Begrenzung je Instanz und Stunde (Aufrufe und Paare nach Bestand); Warnung bei vielen `unknown` je Aufruf und über 24 Stunden; Inhalt weder gespeichert noch protokolliert; Schalter standardmässig aus (#92) | tief | D | Im Test (#92) |
| I17 | Rückschlüsse aus der Besetzungsabfrage (#102, KONZEPT-IDENT IA8): Aus Zeitpunkt und Modul einer Abfrage lässt sich schliessen, dass dort eine Aufhebung der eingeschränkten Bearbeitung oder ein Halt über das Schulpräsidium läuft (KONZEPT-ROLLEN EA8, HI2/HI6); die Stufe «eine» ist an kleinen Schulen einer Person zuzuordnen | Personen mit Halt- oder Einschränkungsrecht | mittel | tief | Anfrage ohne Konto, Ressource, Datensatz oder Geschäftsnummer; Antwort nur Stufe (none, one, many) und Entzug in 30 Tagen, keine Kennungen, keine Anzahl; nur eigene Modulrollen mit `restrict_processing` und nur Organisationen der Instanz; Entzüge ohne Konto, nur Tag; Protokoll jeder Abfrage ohne Rollen und Einmalwert, 12 Monate, ohne Auswertung; Begrenzung je Instanz und je Organisation | tief | D | Im Test (#102) |

**Höchste Restrisiken:** I3, I8 und I11 bleiben «mittel», bis der zweite Faktor für Administrationen nachgewiesen
(#63), die Etappe 3 gebaut (#36) und Auskunft, Berichtigung und die Frist der Historie geregelt sind. I1, I2 und I7
sind heute «mittel» und erreichen «tief» erst mit dem Token je Modul und Organisation (#36), der Bestätigung durch
Organisations-Admins (#38) und mit Rechtsgrundlagen und Vertrag. Für I13, I14 und I15 sind Massnahmen gebaut (#81, #82, #84, Status Im Test).

## 4. Massnahmen und Nachweise

| Massnahme bzw. Nachweis | Wo | Status |
|---|---|---|
| Automatisierte Tests mit zwei Organisationen, Prüfung der Claims gegen die Schemas der Architektur (#12) | Tests, CI mit SQLite und PostgreSQL | Im Test |
| Unabhängige Datenschutzprüfung je grösserer Änderung (privacy-reviewer), Auflagen eingearbeitet | [BETRIEB.md](BETRIEB.md) §6; Folge-Issues #76, #77, #78 | Im Test |
| Sicherheitsnachweis: ASVS Level 2, Scan, Penetrationstest (API C10) | vor Produktivbetrieb | Offen |
| Zweiter Faktor für Administrationen, weitere Anmeldewege (#63) | Nachweis auf test | Offen |
| Protokoll der Lesezugriffe auf «besonders schützenswert» (DB B11) | aus Sicht des Projekts heute nicht nötig (höchste Datenklasse «personenbezogen»), ZU PRÜFEN; mit Etappe 3 (#36) neu beurteilen | Offen |
| Schulung bzw. Anleitung der Organisations-Admins (bestätigen, entziehen, Rollen) | mit der Oberfläche der Rollenverwaltung (#38) | Offen |
| Ablauf bei Datenschutzverletzungen (DB B13) | Betriebskonzept | Offen |
| Sicherung, Wiederherstellungstest, Datenort, Vertrag über das Bearbeiten im Auftrag | Betrieb; [Verzeichnis](DATENSCHUTZ-VERZEICHNIS.md) §1 | Offen |
| Rechtsgrundlage je Bearbeitung | öffentliches Organ; [Vorlage im Core](https://github.com/MarkusKeller8200/EduKSX-Core/blob/main/docs/VORLAGE-RECHTSGRUNDLAGENANALYSE.md) | Offen |
| Nachweis für das ISMS der Schule | [NACHWEIS-ISMS.md](NACHWEIS-ISMS.md) | In Arbeit |

## 5. Ergebnis

| Punkt | Ergebnis | Status |
|---|---|---|
| Folgenabschätzung nötig | Ja (DB-Standard B10: Ident stellt Personendaten online für viele Personen bereit; #42) | Im Test (dieser Entwurf) |
| Restrisiko | Aus Sicht des Projekts erst tragbar, wenn das Token je Modul und Organisation gilt (#36), Organisations-Admins bestätigen (#38), I13 und I14 gelöst sind, der Sicherheitsnachweis vorliegt, der zweite Faktor für Administrationen nachgewiesen ist (#63), Sicherung, Datenort und Vertrag stehen und Auskunft, Berichtigung und die Frist der Historie geregelt sind. Heute läuft Ident nicht produktiv | Offen (Urteil der verantwortlichen Stelle) |
| Vorabkontrolle nötig | Im Plattformbetrieb voraussichtlich ja; den Entscheid trifft die bzw. der Datenschutzbeauftragte. Eingereicht am …, Stellungnahme vom … | Offen |
| Besondere Personendaten | Aus Sicht des Projekts heute keine (Einschätzung #42, ZU PRÜFEN). Mit den Zuweisungen der Etappe 3 (#36) können Geltungsbereiche auf einzelne Lernende verweisen; das Projekt behandelt diese wie besondere Personendaten (Core, O11). Das Formular im Paket kreuzt das Merkmal deshalb vorsorglich an. Mit #36 werden diese Abschätzung, das Verzeichnis und `DATENSCHUTZ.md` nachgeführt | Offen (#36) |
| Freigabe durch die verantwortliche Stelle (Kunde) | Name, Funktion, Datum | Offen |

## 6. Verlauf

- 2026-12-18: I17 (Rückschlüsse aus der Besetzungsabfrage, #102) ergänzt; I8 um Halt-Recht, Bestätigungsreferenz und Meldeaufträge nachgeführt (#95, Auflage C11).
- 2026-12-18: I8 um den Halt mit zweiter Betreiberperson ergänzt (#96), mit möglichen Gründen nach IDG; I7 und I8 verweisen auf Vorlage Auftragsbearbeitung Teil E (Architektur #265).
- 2026-12-18: I1 und I8 zu den Zuweisungen und zum Claim Version 2 nachgeführt (#36, T1–T4); `pupil` und `relation` bleiben bis T5 gesperrt (vor T5 Abschnitte 2 und 5 nachführen).
- 2026-12-18: I11 um das Audit der Vergabe ergänzt (#36, Hinweis H3).
- 2026-12-18: I16 (Ausforschen über den Bestandsabgleich, #92) ergänzt.
- 2026-12-18: I15 (Wiederbeleben nach dem Zurückspielen einer Sicherung, Löschregister verschlüsselt und angewendet, #84) ergänzt.
- 2026-12-18: I13 (Löschung nie verknüpfter Konten nach 30 Tagen, #81) und I14 (Konto erst mit dem ersten Vorschlag, #82) mit Massnahmen nachgeführt.
- 2026-12-18: Abschnitte 2 bis 5 ausgefüllt, Risiken I1 bis I14 bewertet, Verweis auf das Paket für die Vorabkontrolle im Core (#68).
- 2026-12-18: Risiken «Ausfall der Brücke» und «Kontoübernahme über Metadaten» ergänzt (#62, Datenschutzprüfung B8).
- JJJJ-MM-TT: angelegt.
