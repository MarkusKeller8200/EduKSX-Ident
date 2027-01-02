# Plan: Übertritt in Ident (#37, Etappe 4)

Stand 28.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-IDENT.md` §3d (UT1–UT16), IA11 und IA13, beschlossen am 24. und 25.12.2026.
Die Registry führt den Übertritt, Ident führt nur die Zuweisungen. Ziel ist 0.5.0; die fertige 0.4.0 ist seit dem 28.12.2026 veröffentlicht.
Bis zur Beurteilung durch die Fachperson Datenschutz (UT13) nur erfundene Daten.

## Teile

| Teil | Inhalt | Status |
| --- | --- | --- |
| 1 | Meldung der Registry annehmen, Zuweisungen am gemeldeten Stand halten und beenden, Löschfrist (UT2, UT3, UT7, UT8, UT11, IA11) | Im Test |
| 2 | Anmeldung an der Registry ohne Zugehörigkeit, eigene Liste in Portal und Überprüfung, Bereich «Übertritt» der Person, Bestandsabgleich (UT12) | Im Test |
| 3 | Zuweisungen aus der Registry bestätigen (UT5, UT6, UT14, UT16, IA13) | Im Test |
| 4 | Fall C: Zuweisung mit `transition_case` (UT7) | Im Test |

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

## Teil 3

| Nr. | Regel | Status |
| --- | --- | --- |
| T13 | Einlösecodes hinterlegen, lesen und löschen; Ident kennt nur Kennung, Hashwert und Frist; höchstens 1000 je Übertritt, 14 Tage | Im Test |
| T14 | Einlösen erst nach der Anmeldung mit dem eigenen Konto, Code nie in Pfad, Abfrage oder Protokoll; Fehler immer gleich; Zurückziehen unter «Meine Schulen und Rollen» | Im Test |
| T15 | Übergabe höchstens 10 Minuten, je Instanz und Übertritt eine; Bestätigung nur mit dem Recht, Rollen zu vergeben, frischem Passkey und nie für sich selbst | Im Test |
| T16 | Jeder Eintrag durchläuft alle Regeln der Vergabe einzeln; nach aussen nur «entstanden» oder «nicht entstanden» | Im Test |
| T17 | Leitung einer abgebenden Schulverwaltung: nur mit Code, nur für die ganze Schulgemeinde, höchstens drei | Im Test |
| T18 | Registry liest nur, was sie selbst übergab, und beendet einzelne dieser Zuweisungen sofort; die Person erhält eine Mitteilung | Im Test |
| T19 | Abschluss, Sperre der Instanz und Widerruf des Tokens löschen offene Übergaben; der Abschluss auch die Codes | Im Test |
| T20 | Schreibende Scopes je an einer eigenen Instanz, nur Registry, Token höchstens 90 Tage (IA11) | Im Test |

## Getroffene Wahl

| Frage | Wahl | Status |
| --- | --- | --- |
| Neue Übergabe, solange eine offen ist (IA13 nennt nur «höchstens eine») | ersetzt die bisherige; eine Seite mit der alten bestätigt nichts mehr | Im Test |
| Eine gleiche Rolle besteht schon | die neue Bestätigung ersetzt sie, die Seite sagt es; eine ausgesetzte bleibt ausgesetzt, der Eintrag entsteht nicht | Im Test |
| Eintrag wird erst nach dem Anzeigen möglich | entsteht nicht: Die Person hat den Namen nicht gesehen | Im Test |
| Eintrag mit Code lässt sich nicht bestätigen | Knopf «Eintrag abweisen» verbraucht den Code (IA13), Abbrechen nicht | Im Test |
| Person ohne Konto in Ident löst einen Code ein | geht nicht, Ident legt kein Konto an (UT6 verlangt ein bestätigtes Konto) | Im Test |
| Rolle für ein einzelnes Kind (`transition_case`) | entsteht nur mit der Bestätigung im Portal, nie mit `ident:assign`: Die Kennung des Kindes gehört nicht in Befehle und Aufträge | Im Test |
| Wer sieht, dass es eine solche Rolle gibt (UT7) | nur, wer an der aufnehmenden Schule Rollen vergibt, und die Person selbst. Revision, Datenschutz und Datenverantwortung sehen den Eintrag unter den Personen nicht, auch nicht im Filter nach Rolle. Im Protokoll der Schule steht der Schritt für sie ohne Person und Rolle, und die Verwaltung eines Moduls erfährt davon nichts | Im Test |
| Kennung des Kindes | steht nur im Token der Registry und in deren eigener Schnittstelle; Portal und `ident:assign list` nennen «Einzelner Schulwechsel» ohne Kennung | Im Test |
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

## Prüfung von Teil 3 (28.12.2026)

Unabhängiger Agent, Code und Datenschutz, keine Befunde mit Schwere «hoch». Das ist keine Freigabe. Die Behebungen sind mit Tests
belegt, soweit unten nichts anderes steht, aber nicht erneut unabhängig geprüft. PostgreSQL, gleichzeitige Schritte und der
Versand von Mails sind nicht geprüft.

| Befund | Folge | Status |
| --- | --- | --- |
| Ein Eintrag, der erst nach dem Anzeigen möglich wurde, entstand ohne gezeigten Namen | behoben | Im Test |
| Ein abgewiesener Code liess sich auf der Seite nie verbrauchen | Knopf «Eintrag abweisen» | Im Test |
| Ersetzte Zuweisung fehlte im Sicherheitsprotokoll; doppelte Einträge meldeten beide «entstanden» | behoben | Im Test |
| Verklemmung zwischen Bestätigung und Austritt möglich | gleiche Sperrfolge und bis zu drei Versuche (nicht nachgestellt) | Im Test |
| Übergabe blieb gültig, wenn die Instanz die Schule verlor | behoben | Im Test |
| Abbrechen löschte eine neuere Übergabe aus einem anderen Fenster | behoben | Im Test |
| Lesen der Codes und Zuweisungen stand nur mit der Instanz im Protokoll | jetzt mit Organisation, Übertritt, Anzahl und Ergebnis | Im Test |
| Tagesgrenzen liessen sich mit gleichzeitigen Anfragen überschreiten | zuerst zählen, dann prüfen (gleichzeitig nicht nachgestellt) | Im Test |

Zweite Prüfung der acht Behebungen am 28.12.2026, anderer unabhängiger Agent: Sie halten, keine Befunde mit Schwere «mittel» oder
«hoch». Fünf kleine Befunde sind behoben, aber nicht erneut unabhängig geprüft. Das ist keine Freigabe.

| Befund (alle tief) | Folge | Status |
| --- | --- | --- |
| Beim Lesen der Codes fehlte die Anzahl im Protokoll | ergänzt, mit Test | Im Test |
| Nach einem zurückgerollten Ersatz stimmte die geladene Zuweisung nicht mehr mit der Datenbank überein (ohne bleibende Wirkung) | behoben, mit Test | Im Test |
| «Eintrag abweisen» stand auch bei einem noch nicht eingelösten Code, und die Folge war nicht genannt | nur bei eingelöstem Code, mit Erklärung | Im Test |
| Die Angabe, was die Seite gezeigt hat, war nicht an die handelnde Person gebunden | gebunden, mit Test | Im Test |
| Eine erst nach dem Anzeigen entstandene gleiche Rolle wurde ohne Hinweis ersetzt | der Eintrag entsteht dann nicht, mit Test | Im Test |

## Abgleich mit dem Konzept (28.12.2026)

| Punkt | Folge | Status |
| --- | --- | --- |
| BA18 beschlossen wie gebaut | Verweise nachgeführt | Im Test |
| UT15 Grenzen für das Schuljahr | Umgesetzt mit #214: geprüft nur bei der ersten Meldung zu einer Kennung, Datum in der Schweiz | Im Test |
| Nachtrag zu IA11: eigenes Token je schreibendem Scope, höchstens 90 Tage gültig | Mit Teil 3 erzwungen in `ident:instance` | Im Test |
| UT14, UT16, IA13 | Umfang von Teil 3 | Im Test |
| UT16: Nach dem Bestätigen «schickt» Ident die Person zurück, UT14 verlangt je Eintrag «entstanden» oder «nicht entstanden» | Gebaut: Die Seite zeigt das Ergebnis, zurück geht es mit dem Knopf. Nach dem Abbrechen geht es sofort zurück | Im Test |

## Nachtrag 02.01.2027 (#244)

| Punkt | Folge | Status |
| --- | --- | --- |
| UT17: ohne Bindung höchstens 90 Tage, dann je Person erneuern | Gebaut mit Erneuern in der «Überprüfung»; ein Ende nach dem 31. Juli weist Ident weiterhin ab, ein späteres Ende innerhalb davon kürzt es auf 90 Tage | Im Test |
| IA17: Liste der Schulgemeinden | Gebaut mit Zustimmung im Portal. Die Art «Schulgemeinde» gibt es in Ident erst seit hier; sie setzt der Betrieb (Wahl von Claude, das Konzept nennt keinen Weg) | Im Test |
| UT12: Ende bei gemeldetem Austritt | Der bestehende `DELETE …/assignments/{id}` genügt (IA17), kein Umbau | Erledigt 🟢 |
| Gegenstück in der Registry | EduKSX-Registry #1045 | Offen |
