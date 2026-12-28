# Übersicht der Arbeitspläne in Ident (Stand 23.12.2026)

Die Dateien in diesem Ordner sind Arbeitspläne der Threads. Verbindlich sind die Konzepte im Architektur-Repository
(`KONZEPT-IDENT`, `KONZEPT-BESTANDSABGLEICH`). Jede Plandatei enthält den Originalplan und danach die Prüfung gegen
den Stand der Repos. Status je Punkt: Offen, In Arbeit, Im Test, 🟢 Erledigt.

## Abgelegte Pläne

| Plan | Erledigt | Im Test | In Arbeit | Offen | Offene Reste |
| --- | --- | --- | --- | --- | --- |
| [PLAN-84 Löschregister](PLAN-84-loeschregister-2026-12.md) | 17 | 0 | 2 | 2 | L7 und M8 warten auf Operation #214, M6, M10 |
| [PLAN-91 Dienst-Tokens](PLAN-91-dienst-tokens-2026-12.md) | 11 | 0 | 0 | 0 | Frage Datenschutz zum Akteur «Betreiber» im Audit |
| [PLAN-92 Bestandsabgleich](PLAN-92-bestandsabgleich-2026-12.md) | 20 | 0 | 0 | 0 | Issue #92 noch offen, Schalter ab Werk aus bis Operation #214 und #212 |
| [PLAN-95-102 Halt-Recht und Besetzung](PLAN-95-102-halt-besetzung-2026-12.md) | 13 | 0 | 0 | 3 | Aufruf über den Core-Client auf test, `--confirmation` in den Dienst, Mindestbesetzung feiner |

## Laufende Pläne (noch nicht abgelegt)

| Plan | Erledigt | Im Test | In Arbeit | Offen | Stand |
| --- | --- | --- | --- | --- | --- |
| [PLAN-36 Zuweisungen, T5–T8](PLAN-36-zuweisungen-2026-12.md) | 0 | 4 | 0 | 0 | T1–T4 (PR 104), T5 und T7 (PR 131), T6 (PR 133), T8 (PR 134) |
| [PLAN-118-130 Passkey-Pflicht](PLAN-118-130-passkey-pflicht-2026-12.md) | 0 | 9 | 0 | 0 | Erprobung T1–T3, T8 auf test; Lernende, Aufforderung in der Frist |
| [PLAN-132 Zugriffstoken für Dienste](PLAN-132-dienste-zugriffstoken-2026-12.md) | 1 | 15 | 0 | 6 | Aufruf auf test; Zielmodule müssen Scopes nennen; drei Punkte beim Core |
| [PLAN-162 Organisation je Anwendung](PLAN-162-organisation-je-anwendung-2026-12.md) | 0 | 14 | 0 | 6 | Abbruch in Zitadel auf test belegen; Ausnahmen von OA4 im Architektur-Repository |
| [PLAN-37 Übertritt](PLAN-37-uebertritt-2026-12.md) | 0 | 67 | 0 | 4 | Teile 1 bis 3 von 4 gebaut; offen Teil 4 nach #216 |
| [PLAN-183 Rollen im Modul vergeben](PLAN-183-modulrollen-im-modul-2026-12.md) | 0 | 15 | 0 | 1 | Gebaut für 0.5.0, samt Seite im Portal; ab Werk aus, Voraussetzungen vor dem Einschalten offen |
| [PLAN-159 Vorschläge aus Modulen](PLAN-159-vorschlaege-2026-12.md) | 0 | 15 | 0 | 5 | Gebaut für 0.5.0; ab Werk aus, Übergabe aus einem echten Modul offen |
| [PLAN-150 Portal](PLAN-150-portal-2026-12.md) | 9 | 56 | 2 | 6 | Erprobung mit Zitadel auf test (#191), Mailversand und mehr als 50 Einladungen je Tag (#192), Konten beim Anmeldedienst (#194) |

## Fortführung

Diese Übersicht wird bei jeder Prüfung nachgeführt. Beim Abschluss von #36 kommt der Plan mit der Prüfung dazu.
