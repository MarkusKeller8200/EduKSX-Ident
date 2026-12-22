---
name: idg-zh-datenschutz
description: Datenschutz und Informationssicherheit für EduKSX-Registry nach dem IDG des Kantons Zürich (Gesetzmässigkeit, Verhältnismässigkeit, Zweckbindung, besondere Personendaten, Informationssicherheit, Aufbewahrung, Bearbeiten im Auftrag, DSFA bzw. Vorabkontrolle). Verwenden, sobald eine Planung, Umsetzung oder Prüfung Personendaten, Anmeldung, Rechte, Protokolle, Exporte, Schnittstellen oder externe Dienste berührt.
---

# Datenschutz nach IDG Kanton Zürich

Massstab ist das **Gesetz über die Information und den Datenschutz des Kantons Zürich (IDG, LS 170.4)** mit der
**Verordnung (IDV, LS 170.41)**. Schulen im Kanton Zürich sind öffentliche Organe und unterstehen dem IDG; das
Datenschutzgesetz des Bundes (DSG) gilt für sie nicht. Ergänzend gelten die Sachgesetze (z. B. Volksschulgesetz),
das Amtsgeheimnis sowie die Leitfäden und Merkblätter der Datenschutzbeauftragten des Kantons Zürich
(datenschutz.ch), etwa «Bearbeiten im Auftrag», «Cloud Computing», «Informationssicherheit in Volksschulen» und
«Vorgehen beim Einsatz von KI in öffentlichen Organen».

Projektwerte (`[datenschutz]` in `.github/blueprint.toml`): Daten «besonders schützenswert», Schutzbedarf «vertraulich»,
weiteres Recht «IDG (Kanton Zürich)». Offene und beschlossene Punkte stehen in `docs/DATENSCHUTZ.md` (falls vorhanden).

## Prüfpunkte

- **Gesetzmässigkeit (§ 8):** Ein öffentliches Organ darf Personendaten nur bearbeiten, soweit es für eine gesetzlich
  umschriebene Aufgabe nötig ist. Die Aufgabe der Schule, der die Bearbeitung dient, muss benannt sein; fehlt sie, ist
  das blockierend. Besondere Personendaten brauchen eine hinreichend bestimmte Grundlage in einem Gesetz.
- **Verhältnismässigkeit (§ 8):** nur die Daten, die für die Aufgabe geeignet und nötig sind (Datensparsamkeit).
  Jedes neue Feld braucht einen Zweck; Voreinstellungen sind datenschutzfreundlich.
- **Zweckbindung (§ 9):** Daten nur für den Zweck, für den sie erhoben wurden. Weitergabe, Synchronisation in
  andere Systeme und Auswertungen werden gesondert geprüft.
- **Besondere Personendaten (§ 3):** z. B. Gesundheit, sonderpädagogische Massnahmen, Disziplinarmassnahmen,
  religiöse Ansichten, Sozialhilfe. Ausdrücklich markieren und auf eine Datenschutz-Folgenabschätzung hinweisen.
- **Informationssicherheit (§ 7):** angemessene organisatorische und technische Massnahmen nach Schutzbedarf und
  Stand der Technik: Rollen und Rechte nach Need-to-know (auch über API, Export, Suche), Verschlüsselung bei
  Übertragung und Ablage, Protokollierung der Zugriffe, Mehrfaktor für Administratorzugänge, keine Geheimnisse im
  Code.
- **Protokolle und Fehlermeldungen:** keine Personendaten, Tokens oder Passwörter in Logs, Fehlermeldungen, URLs
  oder Analysewerkzeugen.
- **Aufbewahrung und Löschung (§ 5):** Frist je Datenart; nicht mehr benötigte Daten werden dem Archiv angeboten
  bzw. vernichtet, auch in Backups, Exporten und synchronisierten Systemen.
- **Bearbeiten im Auftrag (§ 6, § 25 IDV):** Hosting, Cloud, Bibliotheken mit Netzwerkzugriff und KI-Dienste sind
  ein Bearbeiten im Auftrag; die Schule bleibt verantwortlich. Anbieter, Datenstandort, Unterauftragnehmer,
  Zugriffsmöglichkeiten aus dem Ausland (z. B. CLOUD Act) und Vertrag nach § 25 IDV nennen. Ohne Vertrag bleibt der
  Punkt OFFEN; Personendaten an KI-Dienste nur mit Vertrag und ohne Nutzung zum Training.
- **Datenschutz-Folgenabschätzung und Vorabkontrolle (§ 10):** Bei besonderen Personendaten, neuen Technologien,
  Cloud- oder KI-Einsatz oder vielen Betroffenen eine DSFA empfehlen. Zeigt sie besondere Risiken für die
  Grundrechte, muss das Vorhaben vor dem Einsatz der Datenschutzbeauftragten zur Vorabkontrolle vorgelegt werden –
  das ist ein blockierender Punkt.
- **Rechte der betroffenen Personen (§§ 20 ff.):** Zugang zu den eigenen Personendaten, Berichtigung und Löschung
  bleiben mit der Änderung umsetzbar.
- **Testdaten:** nur erfundene Daten, keine echten Personendaten in Tests, Beispielen, Doku oder Bildschirmfotos.

## Beim Entwerfen

Wer plant oder umsetzt, wendet die Prüfpunkte schon im Entwurf an: Zweck und Aufgabe je neuem Feld festhalten,
besondere Personendaten kennzeichnen, Rechte und Protokollierung mitplanen, externe Dienste mit Anbieter und
Datenstandort nennen. Die unabhängige Prüfung vor dem Abschluss macht der Subagent `privacy-reviewer`.

## Grenzen

- Keine Rechtsauskunft und keine Bestätigung der Datenschutzkonformität. Rechtsfragen werden als ZU PRÜFEN für
  Projektverantwortliche:r bzw. die Datenschutzverantwortlichen der Schule oder die Datenschutzbeauftragte des Kantons
  Zürich markiert.
- Neue oder geänderte Punkte für `docs/DATENSCHUTZ.md` erhalten den Status OFFEN; auf BESCHLOSSEN setzt sie nur
  Projektverantwortliche:r.
