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

Ohne Rückfrage gewählt, umkehrbar bis zum Merge.

| Nr. | Frage | Wahl | Status |
| --- | --- | --- | --- |
| X1 | Welche Funktionsrolle passt (UE4)? | jede, die nach der freigegebenen Zuordnung die bisherige Rolle gibt. Eine eigene Zuordnung für die Übernahme sieht das Schema nicht vor | Im Test |
| X2 | Geltungsbereich (UE4, UE12) | nur die ganze Schule. Ident führt keine Klassen und Standorte und kann solche Kennungen nicht prüfen; diese Einträge werden mit Grund abgewiesen | Im Test |
| X3 | Etwas Neues in einem anderen Modul (UE5) | Schon der blosse Zugang zählt. Hat die Person ihn bereits mindestens so lange, ist er nicht neu | Im Test |
| X4 | Rolle allein im Modul (UE5) | nach den Regeln von §8m, nur wenn dort keine zweite Person nötig ist | Im Test |
| X5 | Sammelbestätigung (UE6) | keine | Im Test |
| X6 | Merker bei bestätigten Vorschlägen (UE12) | 12 Monate wie bei abgelehnten; Dauer ZU PRÜFEN | Im Test |
| X7 | Rückkehr ins Modul nach dem Bestätigen | keine; die Person bleibt im Portal | Im Test |

## Offen

| Punkt | Status |
| --- | --- |
| Ob das Konto mit diesem Modul verknüpft ist, prüft Ident nicht; das Konzept lässt offen, wie es das Subjekt je Modul erkennt (UE12) | Offen |
| Ob eine übergebene Rolle ruht und seit wann (90 Tage, UE5), weiss nur das Modul; das Schema nennt es nicht | Offen |
| Plattformrollen des Betriebs (UE2, PE5) sind nicht Teil dieser Übergabe | Offen |
| Aufgabe und Rechtsgrundlage der Schule, Fristen, Information der Mitarbeitenden (UE13) vor dem Einschalten | Offen |
| Übergabe aus einem echten Modul auf test | Offen |
