# Datenschutz – EduKSX-Ident

Arbeitsgrundlage für den Datenschutz in diesem Projekt (aus der Start-Checkliste des GitHub-Blueprints). Sie hält
fest, was zu klären ist – sie ist **keine Aussage, dass das Projekt datenschutzkonform ist**. Jeder Punkt startet mit
Status **OFFEN** und wird erst nach Klärung durch Projektverantwortliche:r auf **BESCHLOSSEN** gesetzt (mit Datum und
Quelle bzw. Entscheid).

| Grundlage         | Wert                |
| ----------------- | ------------------- |
| Daten             | Personendaten       |
| Schutzbedarf      | vertraulich         |
| Anwendbares Recht | IDG (Kanton Zürich) |

Werte ändern: `[datenschutz]` in `.github/blueprint.toml`.

> **DSFA bzw. Vorabkontrolle (#42):** DSFA nötig, Vorabkontrolle voraussichtlich nötig; eingereicht wird sie vom
> öffentlichen Organ vor dem Produktivbetrieb. Begründung unter [Entscheide](#entscheide).

## 1. Datenfluss

**Status: OFFEN**

- Welche Personendaten werden erhoben, von wem, zu welchem Zweck?
- Wo werden sie gespeichert (Server, Region, Anbieter) und wohin fliessen sie (Schnittstellen, Exporte, E-Mail)?
- Skizze oder Tabelle: Quelle → Verarbeitung → Ablage → Empfänger.

## 2. Aufbewahrung und Löschung

**Status: OFFEN**

- Aufbewahrungsfrist je Datenart (gesetzliche Grundlage bzw. Archivpflicht).
- Wer löscht wann und wie (automatisch, von Hand)? Wie werden Löschungen nachgewiesen?
- Umgang mit Daten ausgetretener Personen und mit Testdaten.
- Halt auf dem Sicherheitsprotokoll von Ident (#96, HI11): Einträge unter Halt bleiben bis zum Ende des Halts und
  12 Monate danach (höchstens 5 Jahre plus 12 Monate). Anträge bleiben mit Betreiberkürzel 1 Jahr nach dem Entscheid,
  bestätigte so lange, wie ihr Halt läuft. Die zweite Betreiberperson ist bis #36 eine organisatorische Massnahme.
  Eigener Anlass: Schule schriftlich benachrichtigen und das im Geschäftsfall festhalten. Überfällige Halte werden
  dem Betrieb gemeldet. Ein Halt wirkt nicht auf Sicherungen. Status: Offen (Grundlage der längeren Aufbewahrung bei
  der Fachperson).
  - Mögliche Gründe (Recherche 18.12.2026, keine Rechtsauskunft): § 5 IDG (aufbewahren, solange benötigt, höchstens
    10 Jahre, § 8 Abs. 1 Archivgesetz); § 8 IDG (Erforderlichkeit im Einzelfall: Geschäftsnummer, Anlass, jährliche
    Überprüfung); § 7 IDG und § 13 lit. d/e IVSV (Zurechenbarkeit, Nachvollziehbarkeit); § 9 IDG (Zweckbindung, keine
    andere Verwendung); § 20 f. IDG (laufendes Gesuch um Zugang, Art `request`); Verfahrensrecht (Art `proceeding`,
    Vorbild Stadt Zürich AS 236.100 Art. 9quater Abs. 3, dort nur für Videoüberwachung; StPO zu prüfen). Ein Halt ist in IDG, IDV und IVSV nicht
    ausdrücklich geregelt. Status: Offen.
  - Grundlage im Vertrag über das Bearbeiten im Auftrag: [Vorlage Auftragsbearbeitung Teil E](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md)
    (HV1–HV15, Architektur #265, PR 267); eigener Anlass nur bei Sicherheitsvorfall der Plattform oder behördlicher
    Anordnung, mit Meldung an die Schule ohne Namen (KONZEPT-DATENSCHUTZ-ZH §3a, DZ6). Status: Offen (Vertrag noch
    nicht abgeschlossen, Prüfauftrag Frage 21 bei der Fachperson).

## 3. Zugriffskonzept

**Status: OFFEN**

- Rollen und Rechte: wer sieht und ändert welche Daten?
- Anmeldung, Mehrfaktor, Protokollierung der Zugriffe.
- Administratorzugänge und Notfallzugriff.

## 4. Drittanbieter und KI-Dienste

**Status: OFFEN**

- Welche externen Dienste (Hosting, E-Mail, Analyse, Bibliotheken mit Netzwerkzugriff) erhalten Daten?
- KI-Dienste: Werden Personendaten an KI-Dienste übermittelt? Wenn ja, mit welcher Rechtsgrundlage und welchem Vertrag
  (Auftragsbearbeitung, Datenstandort, keine Nutzung zum Training)?
- Verträge und Auftragsbearbeitungen sind festgehalten (Ablageort).

## 5. Backups und Wiederherstellung

**Status: OFFEN**

- Was wird wie oft gesichert, wo liegen die Sicherungen, wie lange werden sie aufbewahrt?
- Sind Sicherungen verschlüsselt? Wann wurde die Wiederherstellung zuletzt getestet?
- Löschregister (#84): Eine laufende Löschung gilt nicht als Zurückspielen (Sperre auf `ident_state`); `encrypt-legacy`
  nur im Wartungsmodus, damit kein Eintrag verloren geht; Betreiberbefehle ruhen, solange das Register nicht angewendet
  ist. Status: Offen (umgesetzt mit #84, Prüfung im Test ausstehend).
- Löschregister (#84, M7): Nach `encrypt-legacy` keine Klartextzeilen in Produktion (`/health` meldet sonst «degraded»,
  Klartext nach verschlüsselten Zeilen gilt als untergeschoben); Ablauf für den Schlüsselwechsel in BETRIEB.md §10.
  Status: Offen (Schlüsselwechsel noch nicht gebaut).

- Bestandsabgleich (#92): Rechtsgrundlage und Aufgabe der Abfrage durch die Module (Verzeichnis: OFFEN), Frist des
  Protokolls `ident.accounts_status*` (14 Tage) bestätigen, Einschalten in Produktion erst mit Proxy ohne Inhalt
  (Operation #212). Status: Offen.

## 6. Rechte der betroffenen Personen

**Status: OFFEN**

- Auskunft, Berichtigung, Löschung: Ablauf und zuständige Stelle.
- Information der betroffenen Personen (Datenschutzerklärung bzw. Hinweis in der Anwendung).

## Entscheide

| Datum | Punkt | Entscheid | Quelle | Status |
| ----- | ----- | --------- | ------ | ------ |
| 2026-12-18 | DSFA bzw. Vorabkontrolle (#42) | **DSFA nötig**, **Vorabkontrolle voraussichtlich nötig** (siehe unten). Einreichen und Ausfüllen der DSFA laufen als Folge-Issue vor dem Produktivbetrieb. | IDG ZH § 10, IDV § 24; Merkblatt «Vorabkontrolle» der Datenschutzbeauftragten des Kantons Zürich, Version 3.1 (Oktober 2025); DB-Standard B10 | Im Test |

### DSFA bzw. Vorabkontrolle (#42)

Einschätzung als Arbeitshilfe, keine Rechtsberatung. Ob die Vorabkontrolle tatsächlich nötig ist, entscheidet die bzw.
der Datenschutzbeauftragte auf Grundlage der DSFA.

- **Rechtsgrundlage:** Birgt eine Bearbeitung besondere Risiken für die Grundrechte der Betroffenen, legt das
  öffentliche Organ sie vorab der bzw. dem Datenschutzbeauftragten zur Vorabkontrolle vor (§ 10 IDG, § 24 IDV). Ob
  besondere Risiken bestehen, zeigt die DSFA.
- **Merkmale nach § 24 IDV bzw. Merkblatt, die bei Ident zutreffen:**
  - *Abrufverfahren:* Die Module beziehen Organisationen und Modulrollen über das Token (`appendClaims`).
  - *Grosse Zahl Betroffener:* alle Lehrpersonen und Verwaltungsangestellten der angeschlossenen Schulen.
  - *Gemeinsame Bearbeitung durch mehrere öffentliche Organe:* Ident ist mandantenfähig; ab drei Schulen bzw.
    Schulgemeinden trifft das Merkmal zu.
  - *Zusammenführen aus verschiedenen Quellen:* Angaben aus Zitadel und Edulog.
- **Merkmale, die nicht zutreffen:** keine besonderen Personendaten (höchste Datenklasse «personenbezogen»), keine
  Daten von Lernenden (werden abgewiesen), keine automatisierten Einzelentscheide, kein Profiling, keine Überwachung.
- **Folgerung:** Die DSFA ist nötig (auch nach DB-Standard B10, weil Ident Personendaten online für viele Personen
  bereitstellt). Die Vorabkontrolle ist wegen der zutreffenden Merkmale voraussichtlich nötig.
- **Wer und wann:** Einreichen muss das öffentliche Organ, das Ident einsetzt (Schule bzw. Schulgemeinde), nicht das
  Projekt. Unterlagen: ISDS-Konzept, DSFA nach Formular der Datenschutzbeauftragten, Rechtsgrundlagenanalyse, bei
  Auslagerung Nachweis der Geheimhaltung und Vertragsentwurf. Zeitpunkt: frühzeitig, spätestens vor dem
  Produktivbetrieb. Die Vorlage [`DATENSCHUTZ-FOLGENABSCHAETZUNG.md`](DATENSCHUTZ-FOLGENABSCHAETZUNG.md) bereitet die
  DSFA vor; geprüft durch eine Fachperson ist sie noch nicht.
- **Stand 18.12.2026 (#68):** Die Folgenabschätzung ist als Entwurf ausgefüllt (Risiken I1 bis I14). Die unabhängige
  Datenschutzprüfung nennt drei Lücken, die vor der Vorabkontrolle zu klären sind: Das Token trägt Modulrollen ohne
  Bezug zur Organisation (I1), Konten ohne Kennung des Anmeldedienstes haben keinen Löschweg (I13), ausserhalb von
  Edulog entstehen Konten ohne Rollenprüfung (I14). I13 und I14 sind mit #81 und #82 umgesetzt (Status: Im Test):
  Nie verknüpfte Konten werden nach 30 Tagen gelöscht, und ein Konto entsteht nur mit dem ersten Vorschlag für eine
  aufgenommene Organisation. Die endgültige Regel für weitere Anmeldewege (Entra ID, Google) klärt EduKSX-Architektur #242.
  Offen daraus: Löschregister verschlüsseln, getrennt sichern und nach einer Wiederherstellung anwenden (B3 Nr. 2–4);
  Altbestand von Konten ohne Edulog-Kennung aus der Zeit vor #82 vor dem Produktivbetrieb bereinigen; Zitadel legt bei
  unbekannter Schule weiterhin einen Benutzer an (Regel mit #242).
  Formular,
  ISDS-Konzept und die Fragen an die Datenschutzbeauftragte liegen für Ident und das Rollenmodell gemeinsam im Core:
  [Unterlagen für die Vorabkontrolle](https://github.com/MarkusKeller8200/EduKSX-Core/blob/main/docs/vorabkontrolle/README.md).
  «Keine besonderen Personendaten» gilt für den heutigen Stand; mit den Zuweisungen der Etappe 3 (#36) wird das neu
  beurteilt. Status: Im Test.
