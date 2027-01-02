# Plan: Lokal geführte Rollen als Vorschläge übernehmen (#159)

Stand 28.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8n (RO31, UE1 bis UE13), `docs/KONZEPT-IDENT.md` IA12,
Schemas `access-proposals-request` und `access-proposals`. Auftrag der projektverantwortlichen Person vom 28.12.2026: in 0.5.0
möglichst alles umsetzen, worauf andere Module warten. Gegenstück ist die Übergabe im Modul (EduKSX-Core).

## Was gebaut wird

| Nr. | Teil | Inhalt | Konzept | Status |
| --- | --- | --- | --- | --- |
| V1 | Schnittstelle | `POST /api/v1/access/proposals`, Scope `ident:access.proposals` allein an einer eigenen Instanz. Die Antwort nennt nur die Anzahl, nie was aus einem Eintrag wird. Je Instanz und Schule höchstens eine offene Übergabe, 10 Minuten | UE3, IA12 | Im Test |
| V2 | Bestätigen der Übergabe | Portalseite «Bisherige Rollen übernehmen» mit frischem Passkey; zeigt jeden Eintrag und den Grund, wenn kein Vorschlag entsteht. Namen nur von Personen der eigenen Schule | UE2, UE4 | Im Test |
| V3 | Entscheid je Vorschlag | Portalseite «Vorschläge»: übernehmen oder ablehnen, nie für sich selbst, mit zweiter Person, wo die Rolle sie braucht | UE6 | Im Test |
| V4 | Nie mehr Rechte | Vergleich der wirksamen Rechte in allen Modulen der Schule, beim Anzeigen und nochmals beim Übernehmen. Sonst höchstens die Rolle allein in diesem Modul, höchstens 12 Monate. Das Ende ist höchstens das bisherige | UE5 | Im Test |
| V5 | Verfall und Merker | 30 Tage offen; ein verfallener Vorschlag lässt sich einmal erneut übergeben, ein abgelehnter 12 Monate nicht | UE7 | Im Test |
| V6 | Sicht der Person | offene Vorschläge im eigenen Bereich; Mail beim Entscheid, sobald der Mailversand eingeschaltet ist | UE9 | Im Test |
| V7 | Protokoll | Übergabe, Bestätigung, Entscheid und Verfall; Übergaben nur mit Modul, Schule, Anzahl und Grund, ohne Person | UE10 | Im Test |
| V8 | Einschalten | ab Werk aus: `IDENT_ACCESS_PROPOSALS` und `ident:proposals enable` je Schule und Modul (BETRIEB §9e) | UE11, UE13 | Im Test |

## Getroffene Wahl

Ohne Rückfrage gewählt; mit dem Merge von PR 237 am 28.12.2026 bestätigt.

| Nr. | Frage | Wahl | Status |
| --- | --- | --- | --- |
| X1 | Welche Funktionsrolle passt (UE4)? | jede, die nach der freigegebenen Zuordnung die bisherige Rolle gibt. Eine eigene Zuordnung für die Übernahme sieht das Schema nicht vor | Im Test |
| X2 | Geltungsbereich (UE4, UE12) | nur die ganze Schule. Ident führt keine Klassen und Standorte und kann solche Kennungen nicht prüfen; diese Einträge werden mit Grund abgewiesen | Im Test |
| X3 | Etwas Neues in einem anderen Modul (UE5) | Schon der blosse Zugang zählt. Hat die Person ihn bereits mindestens so lange, ist er nicht neu | Im Test |
| X4 | Rolle allein im Modul (UE5) | nach den Regeln von §8m, nur wenn dort keine zweite Person nötig ist | Im Test |
| X5 | Sammelbestätigung (UE6) | keine | Im Test |
| X6 | Merker bei bestätigten Vorschlägen (UE12) | 12 Monate wie bei abgelehnten; Dauer ZU PRÜFEN | Im Test |
| X7 | Rückkehr ins Modul nach dem Bestätigen | keine; die Person bleibt im Portal | Im Test |

## Unabhängige Prüfung vom 28.12.2026

Zweite Prüfung von Code und Datenschutz nach dem Merge von PR 237, nichts Blockierendes. «Im Test» heisst: behoben und mit
automatischen Tests geprüft, ausser wo etwas anderes steht.

| Nr. | Befund | Umsetzung | Status |
| --- | --- | --- | --- |
| B1 | Das Recht, im Modul selbst Rollen zu vergeben (#183), zählte beim Vergleich nicht (UE5) | zählt als eigenes Recht je Modul | Im Test |
| B2 | Eine geerbte Zugangsrolle zählte als bisheriges Recht | Zugangsrollen erbt niemand, wie im Token. Ohne eigenen Test | Im Test |
| B3 | Rollen, die eine Grundlage verlangen (E49), erhielten von selbst `vorschlag/…` | die Seite fragt die Grundlage ab | Im Test |
| B4 | Die Verwaltung eines Moduls konnte eine Rolle für ein einzelnes Kind sehen (UT7) | ausgenommen | Im Test |
| B5 | Ein Antrag, der auf die zweite Person wartet oder abgelehnt ist, stand als «Übernommen» da | der Vorschlag führt neu die Zuweisung daraus; Anzeige und Mail nennen «Beantragt» oder «Nicht übernommen» | Im Test |
| B6 | Das Protokoll der Schule verriet, wer eine Rolle für ein einzelnes Kind hat | Person und Rolle sieht dort nur, wer Rollen vergibt, und die Person selbst | Im Test |
| B7 | Entscheide über Vorschläge blieben nur 1 Jahr im Protokoll | 5 Jahre wie andere Entscheide über Rollen. Ohne eigenen Test | Im Test |
| B8 | Der Filter im Protokoll zeigte die Entscheide nicht | eigene Gruppe. Ohne eigenen Test | Im Test |
| B9 | Offene Übergaben überlebten den Widerruf des Tokens und die Sperre der Instanz | werden gelöscht | Im Test |
| B10 | Die Seite rechnete für jede Zeile alles neu | höchstens 50 Zeilen, Angaben der Schule einmal gelesen; nie beim Entscheiden | Im Test |
| B11, B12 | Austritt aus der Schule gleichzeitig mit Übergabe oder Entscheid | die Zugehörigkeit wird zuerst gesperrt; gezeigt wird nur, wer bestätigt dazugehört. Der Wettlauf selbst ist nicht automatisch getestet | Im Test |
| B13 | Erneutes Einschalten behielt den alten Auftrag | der neue Auftrag gilt | Im Test |
| B14 | Dieselbe Übergabe mit anderer Reihenfolge der Felder war nicht sicher erkannt | Vergleich unabhängig von der Reihenfolge und genau nach Typ | Im Test |
| B15 | «Protokoll ohne Person» stimmt nur für Übergabe und Bestätigung | Texte berichtigt | Im Test |

## Offen

| Punkt | Status |
| --- | --- |
| Ob das Konto mit diesem Modul verknüpft ist, prüft Ident nicht; das Konzept lässt offen, wie es das Subjekt je Modul erkennt (UE12) | Offen |
| Ob eine übergebene Rolle ruht und seit wann (90 Tage, UE5), weiss nur das Modul; das Schema nennt es nicht | Offen |
| Plattformrollen des Betriebs (UE2, PE5) sind nicht Teil dieser Übergabe | Offen |
| Aufgabe und Rechtsgrundlage der Schule, Fristen, Information der Mitarbeitenden (UE13) vor dem Einschalten | Offen |
| Übergabe aus einem echten Modul auf test | Offen |

## Nachtrag 02.01.2027 (#246)

| Punkt | Folge | Status |
| --- | --- | --- |
| Module ohne Schule beim Konto übergeben keine Rollen (UE5) | Ident weist sie beim Erfassen der Instanz und bei jeder Übergabe ab | Im Test |
