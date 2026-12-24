# Plan: Übertritt in Ident (#37, Etappe 4)

Stand 24.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-IDENT.md` §3d (UT1–UT13) und IA11, beschlossen am 24.12.2026.
Die Registry führt den Übertritt, Ident führt nur die Zuweisungen. Gemergt wird nach der fertigen 0.4.0.
Bis zur Beurteilung durch die Fachperson Datenschutz (UT13) nur erfundene Daten.

## Teile

| Teil | Inhalt | Status |
| --- | --- | --- |
| 1 | Meldung der Registry annehmen, Zuweisungen am gemeldeten Stand halten und beenden, Löschfrist (UT2, UT3, UT7, UT8, UT11, IA11) | Im Test |
| 2 | Anmeldung an der Registry ohne Zugehörigkeit, eigene Liste in Portal und Überprüfung, Bereich «Übertritt» der Person, Bestandsabgleich (UT12) | Offen |
| 3 | Zuweisungen aus der Registry bestätigen (UT5, UT6) | Offen; Schnittstelle fehlt im Konzept, zuerst im Architektur-Repository klären |
| 4 | Fall C: Zuweisung mit `transition_case` (UT7) | Offen; der Core kennt den Geltungsbereich noch nicht (EduKSX-Core #527) |

## Teil 1

| Nr. | Regel | Status |
| --- | --- | --- |
| T1 | `PUT` und `GET /api/v1/transitions/{id}`, Scope `ident:transitions.report`, nur Instanzen der Registry und nur deren Organisationen; Fremdes und Unbekanntes ohne Unterschied 404 | Im Test |
| T2 | Nur eine höhere Nummer wird übernommen; gleiche Meldung ohne Wirkung; sonst 409 mit dem übernommenen Stand; «abgeschlossen» ist endgültig | Im Test |
| T3 | Abschluss beendet sofort alle Zuweisungen des Übertritts, auch gesperrte und Anträge; eine weggefallene Klasse oder Schulgemeinde nur ihre eigenen. Die Registry erfährt es über den Sperrstand | Im Test |
| T4 | Rollen `transition.*` nur zu einem gemeldeten, offenen Übertritt derselben Schule, nur mit gemeldeten Kennungen, Ende spätestens am 31. Juli vor der Aufnahme | Im Test |
| T5 | Protokoll je Meldung mit Instanz, Organisation, Kennung des Übertritts, Nummer und Ergebnis; Kennungen einzelner Kinder nie in Protokoll, Antwort oder Fehler | Im Test |
| T6 | Ab Werk aus (`IDENT_TRANSITIONS_ENABLED`) | Im Test |

## Getroffene Wahl

| Frage | Wahl | Status |
| --- | --- | --- |
| Schuljahr ändert sich nach dem Eröffnen | 422, nicht 409: Eine höhere Nummer würde den Widerspruch nicht lösen | Im Test |
| Reihenfolge der Kennungen | ohne Bedeutung, gilt als gleicher Inhalt | Im Test |
| Löschen vor Ablauf von 12 Monaten | erst nach dem 31. Juli und nur ohne Zuweisung. Vorher könnte eine alte Meldung einen abgeschlossenen Übertritt wieder eröffnen | Im Test |
| Übertritt, dessen Abschluss nie gemeldet wird | gelöscht 12 Monate nach dem 31. Juli, an dem jede Zuweisung endet | Im Test; Dauer ZU PRÜFEN (Architektur #22) |
| Bestehende Zuweisungen `transition.*` | Die erste Meldung ihres Übertritts beendet, was nicht zum Stand passt oder zu lange läuft. Nennen sie keinen Übertritt, bleiben sie bis zu ihrem Enddatum | Im Test |
| Abgewiesene Meldung (ungültig oder fremd) | steht nur mit Instanz und Ergebnis im Protokoll, weil ihre Angaben ungeprüft sind | Im Test |

## Prüfung der Umsetzung (24.12.2026)

Unabhängiger Agent, Code und Datenschutz, Urteil «mit Auflagen». Das ist keine Freigabe.

| Befund | Folge | Status |
| --- | --- | --- |
| Ältere Zuweisung mit zu spätem Ende blieb bestehen | endet mit der ersten Meldung | Im Test |
| Aufräumen übersprang Zeilen bei mehr als 200 Übertritten | blättert nach Kennung | Im Test |
| Verklemmung zwischen Meldung und Vergabe möglich (nicht nachgestellt) | Meldung wird bis zu dreimal versucht | Im Test |
| Das Schema erlaubt ein Schuljahr bis 2100; ein Fehler der Registry hielte den Stand jahrzehntelang | Obergrenze (z. B. höchstens zwei Jahre voraus) im Architektur-Repository klären | Offen |
