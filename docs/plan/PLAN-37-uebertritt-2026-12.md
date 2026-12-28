# Plan: Übertritt in Ident (#37, Etappe 4)

Stand 28.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-IDENT.md` §3d (UT1–UT16), IA11 und IA13, beschlossen am 24. und 25.12.2026.
Die Registry führt den Übertritt, Ident führt nur die Zuweisungen. Ziel ist 0.5.0; die fertige 0.4.0 ist seit dem 28.12.2026 veröffentlicht.
Bis zur Beurteilung durch die Fachperson Datenschutz (UT13) nur erfundene Daten.

## Teile

| Teil | Inhalt | Status |
| --- | --- | --- |
| 1 | Meldung der Registry annehmen, Zuweisungen am gemeldeten Stand halten und beenden, Löschfrist (UT2, UT3, UT7, UT8, UT11, IA11) | Im Test |
| 2 | Anmeldung an der Registry ohne Zugehörigkeit, eigene Liste in Portal und Überprüfung, Bereich «Übertritt» der Person, Bestandsabgleich (UT12) | Im Test |
| 3 | Zuweisungen aus der Registry bestätigen (UT5, UT6) | Offen; Schnittstelle beschlossen (IA13, UT14, UT16) |
| 4 | Fall C: Zuweisung mit `transition_case` (UT7) | Offen; braucht eduksx/core 0.13.0 (#216) |

## Teil 1

| Nr. | Regel | Status |
| --- | --- | --- |
| T1 | `PUT` und `GET /api/v1/transitions/{id}`, Scope `ident:transitions.report`, nur Instanzen der Registry und nur deren Organisationen; Fremdes und Unbekanntes ohne Unterschied 404 | Im Test |
| T2 | Nur eine höhere Nummer wird übernommen; gleiche Meldung ohne Wirkung; sonst 409 mit dem übernommenen Stand; «abgeschlossen» ist endgültig | Im Test |
| T3 | Abschluss beendet sofort alle Zuweisungen des Übertritts, auch gesperrte und Anträge; eine weggefallene Klasse oder Schulgemeinde nur ihre eigenen. Die Registry erfährt es über den Sperrstand | Im Test |
| T4 | Rollen `transition.*` nur zu einem gemeldeten, offenen Übertritt derselben Schule, nur mit gemeldeten Kennungen, Ende spätestens am 31. Juli vor der Aufnahme | Im Test |
| T5 | Protokoll je Meldung mit Instanz, Organisation, Kennung des Übertritts, Nummer und Ergebnis; Kennungen einzelner Kinder nie in Protokoll, Antwort oder Fehler | Im Test |
| T6 | Ab Werk aus (`IDENT_TRANSITIONS_ENABLED`) | Im Test |

## Teil 2

| Nr. | Regel | Status |
| --- | --- | --- |
| T7 | Ohne Zugehörigkeit stellt Ident ein Token nur für die Registry aus, nur an einer fest zugeordneten Anwendung (OA2), nur mit Rollen im Übertritt und nur mit dieser Schule; sonst Meldung wie OA8. Die Schule steht nie zur Wahl | Im Test |
| T8 | Rollen im Übertritt gelten in keinem anderen Modul, auch nicht für Personen der Schule | Im Test |
| T9 | Die abgebende Schule wird bei der Vergabe ausdrücklich genannt (`sending_organization_id`) oder als «nicht in Ident» bezeichnet: Die gemeldeten Kennungen sind zufällig, Ident kann sie nicht zuordnen | Im Test |
| T10 | Endet die Zugehörigkeit an der abgebenden Schule, endet die Zuweisung sofort. Jede Ausstellung prüft sie erneut, dazu die Kontosperre | Im Test |
| T11 | Bestandsabgleich: gültige Zuweisung `active`, nach dem Ende und bei gesperrtem Konto `removed`; nur bei Anfragen mit Organisation (BA18) | Im Test |
| T12 | Portal: nie unter den Personen der Schule; eigene Liste in der Überprüfung, Abschnitt «Übertritt» im eigenen Bereich | Im Test |

## Getroffene Wahl

| Frage | Wahl | Status |
| --- | --- | --- |
| Schuljahr ändert sich nach dem Eröffnen | 422, nicht 409: Eine höhere Nummer würde den Widerspruch nicht lösen | Im Test |
| Reihenfolge der Kennungen | ohne Bedeutung, gilt als gleicher Inhalt | Im Test |
| Löschen vor Ablauf von 12 Monaten | erst nach dem 31. Juli und nur ohne Zuweisung. Vorher könnte eine alte Meldung einen abgeschlossenen Übertritt wieder eröffnen | Im Test |
| Übertritt, dessen Abschluss nie gemeldet wird | gelöscht 12 Monate nach dem 31. Juli, an dem jede Zuweisung endet | Im Test; Dauer ZU PRÜFEN (Architektur #22) |
| Bestehende Zuweisungen `transition.*` | Die erste Meldung ihres Übertritts beendet, was nicht zum Stand passt oder zu lange läuft. Nennen sie keinen Übertritt, bleiben sie bis zu ihrem Enddatum | Im Test |
| Abgewiesene Meldung (ungültig oder fremd) | steht nur mit Instanz und Ergebnis im Protokoll, weil ihre Angaben ungeprüft sind | Im Test |
| Vorschlag aus Edulog an der aufnehmenden Schule wird abgelehnt | Die Rolle im Übertritt bleibt, sie hing nicht an der Zugehörigkeit. Wird eine bestätigte Zugehörigkeit entzogen, endet sie mit | Im Test |
| Konten von Lernenden oder Eltern | Lernende immer. Eltern ausser, sie gehören zur aufnehmenden Schule und führen dort oder an der genannten abgebenden Schule eine wirksame Rolle von Mitarbeitenden: Eine Lehrperson darf auch Elternteil sein. Geprüft bei Vergabe und Genehmigung | Im Test |
| «Nur Mitarbeitende» bei einer Schule ausserhalb von Ident | Ident kennt nur den Ausschluss von Lernenden und Eltern; alles andere bestätigt die Schule je Person (UT6) | Im Test |

## Prüfung der Umsetzung (24.12.2026)

Unabhängiger Agent, Code und Datenschutz, Urteil «mit Auflagen». Das ist keine Freigabe.

| Befund | Folge | Status |
| --- | --- | --- |
| Ältere Zuweisung mit zu spätem Ende blieb bestehen | endet mit der ersten Meldung | Im Test |
| Aufräumen übersprang Zeilen bei mehr als 200 Übertritten | blättert nach Kennung | Im Test |
| Verklemmung zwischen Meldung und Vergabe möglich (nicht nachgestellt) | Meldung wird bis zu dreimal versucht | Im Test |
| Das Schema erlaubt ein Schuljahr bis 2100; ein Fehler der Registry hielte den Stand jahrzehntelang | beschlossen: höchstens zwei Jahre voraus, 31. Juli noch nicht vorbei (UT15), umgesetzt mit #214 | Im Test |

Teil 2, unabhängiger Agent, Code und Datenschutz, Urteil «mit Auflagen». Das ist keine Freigabe. Die Korrekturen hat am 28.12.2026 ein zweiter unabhängiger Agent nachgeprüft (unten).

| Befund | Folge | Status |
| --- | --- | --- |
| Gehört die Person beiden Schulen an, prüfte die Ausstellung die abgebende nicht | gilt jetzt für alle Zuweisungen; der Lauf alle fünf Minuten beendet verwaiste | Im Test |
| Eine nur vorgeschlagene Person erschien mit der Rolle unter den Personen der Schule | Rolle dort nie sichtbar, der Vorschlag selbst bleibt | Im Test |
| Vergabe und gleichzeitiger Austritt | Vergabe hält die Zugehörigkeiten bis zum Abschluss (nicht nachgestellt) | Im Test |
| Eigene Lehrperson mit Elternrolle anderswo wurde abgewiesen | behoben | Im Test |
| Passkey-Pflicht zählt nur Zugehörigkeiten, für Personen ohne gilt keine | ZU PRÜFEN im Architektur-Repository (EduKSX-Architektur #440) | Offen |
| Wird die abgebende Schule in der Datenbank gelöscht, verschwindet die Zuweisung ohne Meldung am Sperrstand | Token und Bestandsabgleich enden trotzdem; Ident löscht heute keine Schulen | Offen |
| Gilt eine ausgesetzte Zuweisung im Abgleich als `active`? Gebaut ist ja: BA18 verlangt «nicht entzogen» und nennt die Aussetzung nicht eigens. `active` gibt nie ein Recht | keine Änderung nötig | Im Test |
| Auskunft über die eigenen Daten nennt den Übertritt nicht | Die Auskunft gibt es in Ident noch nicht (DATENSCHUTZ-VERZEICHNIS) | Offen |

## Nachprüfung der Korrekturen zu Teil 2 (28.12.2026)

Zweiter unabhängiger Agent, Code und Datenschutz, Urteil «mit Auflagen». Das ist keine Freigabe. Die vier Korrekturen halten:
abgebende Schule bei Doppelzugehörigkeit, vorgeschlagene Person, Vergabe und Austritt, Lehrperson mit Elternrolle. Die
Sperrfolge bei Vergabe und Austritt hat er als SQL auf PostgreSQL 18 nachgestellt, nicht mit dem Code der Anwendung. Die
Behebung der zwei Befunde unten ist mit Tests belegt, aber nicht erneut unabhängig geprüft.

| Befund | Folge | Status |
| --- | --- | --- |
| Lernende und Eltern mit Zugehörigkeit zur aufnehmenden Schule konnten eine Rolle im Übertritt erhalten (UT12) | behoben, siehe «Getroffene Wahl» | Im Test |
| Die abgebende Schule stand im Sicherheitsprotokoll des Befehls `ident:assign` (UT14: nur an der Zuweisung) | aus dem Protokoll entfernt | Im Test |

## Abgleich mit dem Konzept (28.12.2026)

| Punkt | Folge | Status |
| --- | --- | --- |
| BA18 beschlossen wie gebaut | Verweise nachgeführt | Im Test |
| UT15 Grenzen für das Schuljahr | Umgesetzt mit #214: geprüft nur bei der ersten Meldung zu einer Kennung, Datum in der Schweiz | Im Test |
| Nachtrag zu IA11: eigenes Token je schreibendem Scope, höchstens 90 Tage gültig | In BETRIEB §14b als Vorgabe; `ident:instance` erzwingt es noch nicht (erlaubt bis 365 Tage). Mit Teil 3 einbauen | Offen |
| UT14, UT16, IA13 | Umfang von Teil 3 | Offen |
