---
name: db-standards
description: Standards für Datenmodell, Schema, Migrationen und Datenzugriffe von EduKSX-Registry (Schlüssel, Mandantentrennung, abwärtskompatible Migrationen, Indizes, Personendaten, Historie). Verwenden, bevor Tabellen, Felder, Beziehungen, Indizes oder Migrationen entstehen oder geändert werden, und wenn Abfragen langsam sind.
---

# Standards für Datenbank und Datenzugriffe

Das Entscheid-Register (`docs/ENTSCHEIDE.md`) und verlinkte Plattform-Standards für Datenbank und API gehen diesen
Regeln vor. Bestehendes Schema und Migrationen zuerst ansehen; gemeinsame Bausteine (z. B. ein Kernmodul)
erweitern, statt dieselben Daten ein zweites Mal zu modellieren.

## Regeln

- **Modell:** klare Entitäten und Beziehungen, sinnvolle Normalisierung, eindeutige Schlüssel, Fremdschlüssel und
  Constraints statt Prüfungen nur im Code. Namen einheitlich nach dem Projektstandard; modulübergreifende Tabellen
  mit klarem Namensraum bzw. Modulschlüssel.
- **Mandanten:** Gehören Daten zu einer Schule bzw. Organisation, ist die Trennung im Modell verankert (Mandant in
  jedem betroffenen Datensatz und in jeder Abfrage), nicht nur in der Oberfläche.
- **Migrationen:** abwärtskompatibel in Schritten (erst erweitern, Daten übernehmen, eine Version später aufräumen),
  mit Rückweg und Hinweis auf lange Laufzeiten oder Sperren bei grossen Tabellen.
- **Leistung:** Indizes passend zu den häufigen Abfragen, keine N+1-Abfragen, Paginierung bei Listen, Kosten von
  Volltextsuche und Sortierung beachten.
- **Personendaten:** nur nötige Felder (Datensparsamkeit), Kennzeichnung besonders schützenswerter Felder,
  Verschlüsselung einzelner Felder, wo der Schutzbedarf es verlangt – mit den Folgen für Suche, Sortierung, Indizes
  und Synchronisation. Löschung und Anonymisierung nach Aufbewahrungsfrist müssen im Modell umsetzbar sein
  (Kaskaden, Verweise, Historie). Massstab: Skill `idg-zh-datenschutz`.
- **Historie und Nachvollziehbarkeit:** wo nötig Erstellt-/Geändert-Angaben oder Änderungsprotokolle, ohne unnötig
  Personendaten zu vervielfachen.
- **Schnittstellen:** Datenmodell und API-Beschreibung (z. B. OpenAPI) passen zueinander; interne Schlüssel oder
  Felder werden nicht ungewollt nach aussen gegeben.

## Plan für eine Änderung

Tabellen bzw. Felder (Typ, Pflicht, Standardwert, Schlüssel, Index), Beziehungen, Migrationsschritte, Risiken und
Testansatz für die Migration; bei Bedarf ein Diagramm (Mermaid).
