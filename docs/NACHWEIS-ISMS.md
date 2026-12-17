# Nachweis ISMS – Modul `ident`

Für das ISMS der Schule (Leitfaden Informationssicherheit in Volksschulen) nach
[KONZEPT-DATENSCHUTZ-ZH](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-DATENSCHUTZ-ZH.md)
§6 (DZ5); Vorlage: Teil D von
[AUFTRAGSBEARBEITUNG-ZH.md](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md).
Arbeitshilfe, keine Rechtsberatung; geprüft durch eine Fachperson (#22).

Stand: JJJJ-MM-TT · Modulversion: X.Y.Z · Höchste Stufe Kanton ZH: [öffentlich / intern / vertraulich] · Verantwortlich: …

| Anforderung | Erfüllt durch das Modul | Erfüllt durch den Betrieb | Aufgabe der Schule |
| --- | --- | --- | --- |
| Zugriffsschutz | Rollen und Rechte (`docs/ROLLEN-RECHTE.md`), MFA für privilegierte Rollen | Härtung, Zugriff nur über VPN | Rollen zuweisen, Austritte melden |
| Protokollierung | Sicherheitsprotokoll, Lesezugriffe (DB B11) | Aufbewahrung, Auswertung | Kontrolle der Protokolle |
| Datensicherung | Export, Löschregister | Sicherung, Restore-Test | – |
| Löschung und Archiv | Fristen je Tabelle (DB B9), «anbieten, dann löschen» (DB B3) | Löschregister ausserhalb der Datenbank | Archivangebot übernehmen oder ablehnen |
| [weitere] | | | |
