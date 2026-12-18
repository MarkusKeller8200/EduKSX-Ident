# Datenschutz-Folgenabschätzung – Modul `ident`

Vorlage aus EduKSX-Architektur ([Modulvorlage](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-MODULVORLAGE.md) 4.3) – kopieren als
`docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md` im Modul. Pflicht nach DB-Standard B10, wenn das Modul Daten der Klasse
«besonders schützenswert» bearbeitet oder Personendaten online für viele Personen zugänglich macht. Für Kunden im Kanton
Zürich gilt **zusätzlich** die Vorlage des Kantons; bei besonderen Risiken legt der Kunde das Vorhaben der bzw. dem
Datenschutzbeauftragten zur **Vorabkontrolle** vor. Arbeitshilfe, keine Rechtsberatung; nur erfundene Beispiele.

Stand: 2026-12-17 · Modulversion: 0.1.0 · Erstellt von: Claude (Entwurf) · Geprüft durch Fachperson: **OFFEN** · DSFA nötig, Vorabkontrolle voraussichtlich nötig (#42, [Entscheide](DATENSCHUTZ.md#entscheide)).

## 1. Vorhaben

- EduKSX-Ident ist die Brücke zwischen der Anmeldung (Zitadel, Edulog) und den Modulen der Plattform. Es führt Konten, Organisationen und bestätigte Zugehörigkeiten und liefert den Modulen Organisationen und Modulrollen im Token. Lernende werden heute abgewiesen; Ident macht keine eigene Anmeldung und speichert keine Passwörter.
- Verweis auf das [Verzeichnis der Bearbeitungen](DATENSCHUTZ-VERZEICHNIS.md) (Zwecke, Daten, Empfänger)
- Neu gegenüber der letzten Fassung: Betrieb mit zwei Instanzen der Brücke (#62), Risiken Verfügbarkeit und Kontoübernahme.

## 2. Notwendigkeit und Verhältnismässigkeit

| Frage | Antwort |
|---|---|
| Ist jede Datenkategorie für den Zweck nötig? Was wurde weggelassen? | |
| Gibt es eine mildere Lösung (weniger Daten, Pseudonyme, kürzere Fristen)? | |
| Wie lange werden die Daten aufbewahrt, und warum so lange? | |
| Werden Daten Minderjähriger bearbeitet? Welche Schutzmassnahmen gelten? | |

## 3. Risiken für die Betroffenen

Eintrittswahrscheinlichkeit und Schwere je Risiko: tief / mittel / hoch.

| Risiko | Betroffene | Wahrscheinlichkeit | Schwere | Massnahmen | Restrisiko |
|---|---|---|---|---|---|
| Unbefugter Zugriff einer anderen Organisation | | | | Mandantentrennung (DB B1), Test mit zwei Organisationen | |
| Zugriff mit gestohlenem Konto | | | | MFA für privilegierte Rechte, kurze Tokens (API C1) | |
| Datenabfluss über Protokolle oder Exporte | | | | Maskierung (API C7), Export nur mit Recht (DB B8) | |
| Verlust oder Verfälschung | | | | Sicherung, Wiederherstellungstest (DB C2), Historie (DB A7) | |
| Bekanntgabe an Dritte ohne Grundlage | | | | Positivlisten (API C4), keine Personendaten in Ereignissen (API B7) | |
| Ausfall der Brücke: Anmeldung und Erneuern der Tokens unmöglich (Verfügbarkeit) | alle Nutzenden | mittel | mittel | Zwei Instanzen ohne Zwischenspeicher, Proxy prüft `/health`, Einspielen nacheinander; bei Totalausfall keine Anmeldung, Sperren wirken spätestens mit dem Tokenablauf (R18, R38); [BETRIEB.md](BETRIEB.md) (#62) | tief (Datenbank oder Host bleiben Einzelpunkte, Betrieb Z3) |
| Kontoübernahme über die Metadaten `edulog_techid` | Lehrpersonen, Schulleitungen | tief | hoch | Ein gesetztes `subject` wird nie überschrieben, Konflikt wird abgewiesen und von der Administration geklärt (#62). ZU PRÜFEN (Status: Offen): wer die Metadaten in Zitadel setzen darf | tief |

## 4. Massnahmen und Nachweise

- Sicherheitsnachweis: ASVS Level 2, Scan, Penetrationstest (API C10) – Datum, Ergebnis
- Protokoll der Lesezugriffe auf «besonders schützenswert» (DB B11)
- Schulung bzw. Anleitung der Organisations-Admins
- Ablauf bei Datenschutzverletzungen (DB B13)

## 5. Ergebnis

- Restrisiko: tragbar / nicht tragbar – Begründung
- Vorabkontrolle nötig: ja / nein – eingereicht am …, Stellungnahme vom …
- Freigabe durch die verantwortliche Stelle (Kunde): Name, Funktion, Datum

## 6. Verlauf

- 2026-12-18: Risiken «Ausfall der Brücke» und «Kontoübernahme über Metadaten» ergänzt (#62, Datenschutzprüfung B8).
- JJJJ-MM-TT: angelegt.
