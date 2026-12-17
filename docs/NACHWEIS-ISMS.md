# Nachweis ISMS – Modul `ident`

Für das ISMS der Schule (Leitfaden Informationssicherheit in Volksschulen) nach
[KONZEPT-DATENSCHUTZ-ZH](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-DATENSCHUTZ-ZH.md)
§6 (DZ5); Vorlage: Teil D von
[AUFTRAGSBEARBEITUNG-ZH.md](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md).
Arbeitshilfe, keine Rechtsberatung; geprüft durch eine Fachperson (#22).

Stand: 2026-12-17 · Modulversion: 0.1.0 · Höchste Stufe Kanton ZH: vertraulich · Verantwortlich: Projektverantwortliche:r EduKSX-Ident · Geprüft durch Fachperson: **OFFEN**

| Anforderung | Erfüllt durch das Modul | Erfüllt durch den Betrieb | Aufgabe der Schule |
| --- | --- | --- | --- |
| Zugriffsschutz | Anmeldung und MFA über Zitadel; Aufrufe aus Zitadel signiert (ZITADEL-Signature, je Ziel eigener Schlüssel), jede Signatur gilt nur einmal (#54); Zugehörigkeit erst nach Bestätigung durch Organisations-Admin, keine Selbstbestätigung; Rollen und Rechte folgen mit dem Rollenkonzept aus eduksx/core (#29, #36) | Härtung, Zugriff nur über VPN | Rollen zuweisen, Austritte melden |
| Protokollierung | JSON-Protokoll mit Maskierung von Personendaten (UseEduksxFormat, #28); Kennungen nur als Hash | Aufbewahrung, Auswertung | Kontrolle der Protokolle |
| Datensicherung | Export, Löschregister | Sicherung, Restore-Test | – |
| Löschung und Archiv | Fristen je Tabelle (DB B9), «anbieten, dann löschen» (DB B3); `signed_callbacks`: rund 11 Minuten, automatisch, ohne Archivangebot | Löschregister ausserhalb der Datenbank | Archivangebot übernehmen oder ablehnen |
| Löschung bei Kontolöschung | `user.removed` aus Zitadel löscht Konto, Zugehörigkeiten und Rollen sofort | – | – |
