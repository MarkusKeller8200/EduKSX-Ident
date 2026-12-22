---
name: ui-richtlinien
description: Richtlinien für die Benutzeroberfläche von EduKSX-Registry (Abläufe, Bildschirme, Zustände, Texte, Barrierefreiheit nach WCAG 2.1 AA, einheitliches Erscheinungsbild). Verwenden, bevor eine Oberfläche entsteht oder sich spürbar ändert, und beim Prüfen von Änderungen an der Oberfläche.
---

# Richtlinien für die Oberfläche

Gibt es einen Gestaltungsstandard bzw. gemeinsame Oberflächenbausteine, gelten diese. Vorhandene Bausteine werden
verwendet, statt neue Varianten zu erfinden.

## Worauf zu achten ist

- **Nutzende und Abläufe:** Für wen ist die Oberfläche (z. B. Lehrpersonen, Schulleitung, Sekretariat, Schülerinnen
  und Schüler, Administration)? Häufige Aufgaben brauchen wenige Schritte; seltene oder gefährliche Aktionen sind
  klar getrennt und fragen nach.
- **Einheitlichkeit:** gleiche Muster für gleiche Aufgaben (Listen, Formulare, Suche, Filter, Dialoge, Meldungen)
  über alle Module hinweg.
- **Barrierefreiheit nach WCAG 2.1 AA:** Kontrast, vollständige Tastaturbedienung mit sichtbarem Fokus,
  Beschriftung aller Bedienelemente für Bildschirmleser, keine Information nur über Farbe, Zoom bis 200 % ohne
  Verlust, ausreichend grosse Bedienflächen auf Tablets.
- **Zustände:** Laden, leere Liste, Fehler, keine Berechtigung, Erfolg. Jeder Zustand hat eine verständliche Anzeige
  mit nächstem Schritt.
- **Texte:** kurz, freundlich, ohne Fachjargon; Fehlermeldungen sagen, was passiert ist und was zu tun ist. Alle
  Texte gibt es in allen Auslieferungssprachen; Platz für längere Übersetzungen ist eingeplant.
- **Geräte:** Darstellung auf Desktop, Tablet und Smartphone, soweit das Projekt sie unterstützt.
- **Datenschutz in der Oberfläche:** nur die Personendaten anzeigen, die für die Aufgabe nötig sind; heikle Angaben
  nicht in Listen, Vorschauen oder Benachrichtigungen (siehe Skill `idg-zh-datenschutz`).

## Entwürfe

- Für neue Oberflächen: Ablauf in Schritten, Aufbau der Bildschirme (Skizze als Markdown, Mermaid oder einfache
  HTML-Datei unter `docs/ui/`), verwendete Bausteine, alle Zustände und die Texte in der Hauptsprache.
- Nur erfundene Beispieldaten in Entwürfen und Bildschirmfotos.
- Was ohne laufende Anwendung nicht geprüft werden kann (z. B. Bildschirmleser, echte Kontraste), wird ausdrücklich
  genannt.
