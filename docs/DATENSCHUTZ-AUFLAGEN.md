# Register der Datenschutz-Auflagen – EduKSX-Ident

Hier stehen die Auflagen aus den Datenschutzprüfungen (anwendbares Recht: IDG (Kanton Zürich)). Das Register gilt ab
Personendaten. Berührt eine Arbeit Personendaten, Anmeldung, Rechte, Protokolle, Exporte, Schnittstellen oder externe Dienste, prüft sie der
Subagent `privacy-reviewer`: zuerst den Plan, dann die Umsetzung. Eine solche Arbeit gilt erst als fertig, wenn ihre
Auflagen hier erfüllt sind. Das Register ist keine Rechtsauskunft und keine Aussage, dass das Projekt
datenschutzkonform ist. Es enthält keine Personendaten.

**Status je Auflage:** Offen, In Arbeit, Im Test, 🟢 Erledigt. Eine Auflage setzt erst die Nachprüfung bzw.
Projektverantwortliche:r auf «Erledigt». Offene Auflagen werden nachgeführt, nie stillschweigend gestrichen.

## Prüfungen

Geprüft hat jeweils der `privacy-reviewer` in eigenem Kontext, nicht die Stelle, die geplant oder umgesetzt hat.

| Prüfung | Datum | Gegenstand (Plan, Issue, PR) | Urteil | Auflagen |
| ------- | ----- | ---------------------------- | ------ | -------- |
| P1 | 01.01.2027 | Umsetzung: Umstieg auf eduksx/core 0.19.0 (#243), Diff vor dem Commit | unbedenklich mit Auflagen | A1 bis A12 |

Urteile: «unbedenklich», «unbedenklich mit Auflagen» oder «nicht freigeben». Ein Urteil über einen Plan gilt nicht für
die Umsetzung.

**Nicht geprüft (P1):** Verhalten der Module mit älterem Core bei gekürzter Herkunft, Sicherungen, Hosting, Verträge, Rechtsgrundlagen, Personalrecht.

## Auflagen

| Nr. | Prüfung | Schwere | Kurztext | Fundstelle bzw. Umsetzung | Status |
| --- | ------- | ------- | -------- | ------------------------- | ------ |
| A1 | P1 | vor dem Echtbetrieb | Frist für beendete Zuweisungen beginnt bei einem Entzug nach dem Ablauf nicht neu; vor dem Beginn Entzogenes bleibt unbekannt | `AssignmentOrigin::ended()`, `AccessAssignmentTest` | Im Test |
| A2 | P1 | vor dem Echtbetrieb | Meldung heikler Befehle kommt ohne Mailversand nicht an: Ersatzkontrolle | BETRIEB §15a Nr. 1 | Offen |
| A3 | P1 | vor dem Echtbetrieb | Ein Halt erfasst das Protokoll der Servicekonten nicht | Doku berichtigt (DATENSCHUTZ.md, BETRIEB §9). Ob er es soll, entscheidet EduKSX-Architektur | Offen |
| A4 | P1 | vor dem Echtbetrieb | Kürzel der Betreiberpersonen bis 5 Jahre nach Ende, höchstens 10 Jahre bei laufendem Konto: Frist bestätigen, Personen informieren | BETRIEB §15a Nr. 5, DATENSCHUTZ.md; Fachperson Datenschutz | Offen |
| A5 | P1 | Hinweis | Neue Tabellen des Core ins Verzeichnis | DATENSCHUTZ-VERZEICHNIS.md | Im Test |
| A6 | P1 | Hinweis | Widerspruch zur Frist beendeter Zuweisungen | DATENSCHUTZ.md | Im Test |
| A7 | P1 | Hinweis | Übergang mit zwei Instanzen vollständig beschreiben | BETRIEB §15a Nr. 3 | Im Test |
| A8 | P1 | Hinweis | Organisation als Spalte im Protokoll der Servicekonten | `ModuleInstances::log()`, Migration `2027_01_01_000200` | Im Test |
| A9 | P1 | vor dem Echtbetrieb | «Schritte des Betriebs» nennt ohne Zweck auch die betroffene Person (schon vorher so) | #250 | Offen |
| A10 | P1 | Hinweis | Protokoll der Schule zeigt Anmeldungen mit Name und Uhrzeit (schon vorher so) | #250 | Offen |
| A11 | P1 | Hinweis | Die Schule informiert die Mitarbeitenden vor dem ersten Lesen des Protokolls | #250 | Offen |
| A12 | P1 | Hinweis | Prüfung und Auflagen in dieses Register | dieses Register | Im Test |

Schwere: blockierend (vor dem Merge), vor dem Echtbetrieb, Hinweis. Nummern werden nicht neu vergeben.
