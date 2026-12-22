# Plan #36 – Zuweisungen, zweite Hälfte (T5–T8)

Grundlage: Rollenkonzept in EduKSX-Core (`docs/KONZEPT-ROLLEN.md`), Verträge in `spec/v2`, KONZEPT-IDENT IA1–IA9.
Umsetzung in eigenen Pull Requests nacheinander. Wo das Konzept eine Wahl lässt, steht sie hier.

| Teil | Inhalt | Status |
|---|---|---|
| T5 | Herkunft einer Zuweisung (E53): `GET /api/v1/access/assignments/{id}` | Im Test |
| T6 | Zuordnung je Schule mit Veröffentlichung, eigene Rollen (E14, E16, R39, R40) | Im Test |
| T7 | Überprüfung zum Schuljahreswechsel (R9, E28, E48) | Im Test |
| T8 | Plattformrollen und erster Organisations-Admin (E24, E25, E54, E87, E88) | Im Test |

## Getroffene Wahl

| Punkt | Wahl | Status |
|---|---|---|
| T5: Antrag, Ablehnung, Beginn in der Zukunft, Zuweisung ohne Modulrolle im anfragenden Modul | gleiche Antwort 404 wie eine unbekannte Zuweisung | Im Test |
| T5: gesperrtes Konto | Zustand `locked`, auch wenn die Zuweisung selbst wirksam ist | Im Test |
| T5: `pupil` und `relation` | bleiben gesperrt: Der Vertrag legt nicht fest, wie ein Token auf eine solche Zuweisung verweist (E45) | Offen (Konzept) |
| T7: Meldeweg | Meldeaufträge wie bei #95, weil Ident keine Oberfläche und keinen Versand hat; je Organisation höchstens ein Erinnerungsauftrag in 30 Tagen | Im Test |
| T7: was bestätigt wird | wirksame Zuweisungen ohne Enddatum, je Zuweisung einzeln; befristete enden von selbst | Im Test |
| T5: Genehmigung nach Löschung des genehmigenden Kontos | `approval` entfällt in der Antwort; der Schritt steht im Sicherheitsprotokoll | Im Test |
| T7: zwei unbestätigte Organisations-Admins | der Lauf sperrt einen und meldet den letzten | Im Test |
| T6: Ausgangsstand | je Schule und Modul wird die Vorlage beim ersten Mal als freigegeben festgehalten; danach wartet jede Erweiterung der Vorlage (E74) | Im Test |
| T6: Update übernehmen | nur ausdrücklich (`--accept-update`), nie nebenbei mit einer anderen Änderung | Im Test |
| T6: neues Recht innerhalb einer Modulrolle | Ident kann es nicht zurückhalten, weil der Claim nur Modulrollen nennt; die automatische Freigabe (E39, E46) entfällt darum vorerst | Offen (Konzept) |
| T6: Version der Konfiguration | Fingerabdruck des Manifests, solange die Vorlage gilt, sonst ein eigener Wert je Version | Im Test |
| T6: eigene Rollen | gelten für alle Module der Schule; Ablösen mit geführter Migration (R23, R24) folgt mit der Oberfläche | Offen |
| T8: zweite Person (E41) | anderes Konto und anderes Betreiberkürzel als der Antrag; der Plattformbetrieb führt die Befehle, eine Betriebsrolle kennt Ident nicht | Im Test |
| T8: wer fachliche Rollen vergibt (E88) | ein Konto mit einem Plattformrecht der Kategorie `access` im selben Modul und ohne Recht der Kategorie `governance`; die Einstellung `grant_ability` des Moduls steht nicht im Manifest | Im Test |
| T8: letzte Betriebsrolle | als solche gilt die letzte wirksame Rolle mit einem Plattformrecht der Kategorie `access`: nicht entziehbar, bei versäumter Überprüfung nur gemeldet | Im Test |
| T8: Nachfolge | ab 60 Tagen vor dem Ende lässt sich die Rolle neu beantragen, damit keine Lücke entsteht | Im Test |
| T8: Rolle «Informationssicherheit der Plattform» | gesperrt, bis Aufgabe und Grundlage geklärt sind (RO16, PP12) | Offen (Konzept) |
| T8: Servicekonten mit Plattformrolle (E64) | #132 liefert Diensten Scopes auch im Plattformkontext; Plattformrollen folgen, sobald der Core sie bei Diensten auswertet | Offen |
| T8: Link und Code (E54) | Link 14 Tage und einmal einlösbar; der Code gilt 10 Minuten und wird erst ausgestellt, wenn die Stelle bereit ist (Vorgabe des Core-Bausteins) | Im Test |
| T8: Angaben für die bestätigende Stelle | Schule, Auftragsreferenz, Funktion und erst nach Link und Code der Name der vorgesehenen Person, damit ein falsch erfasstes Konto auffällt | Im Test |
| T8: zweiter Faktor (E41, E88) | Befehle kennen keinen frischen zweiten Faktor; Ersatz sind Kürzel, Auftrag und Protokoll bis zu angemeldeten Betreiberkennungen (Etappe 10) | Offen (Abweichung, dem Konzept gemeldet) |
| T8: gesperrte Plattformrolle | keine Neuvergabe, solange sie läuft; nur entsperren mit `resume` oder entziehen | Im Test |
