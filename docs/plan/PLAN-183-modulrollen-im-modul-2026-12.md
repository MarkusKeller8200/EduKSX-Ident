# Plan: Rollen eines Moduls im Modul vergeben, in Ident speichern (#183)

Stand 24.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8m (RO30, VM1 bis VM21), Schemas
`module-manifest`, `access-state`, `oidc-claims`. Freigabe für 0.5.0: Kachel vom 23.12.2026. Gemergt wird erst nach der
fertigen 0.4.0. Gegenstücke: EduKSX-Core #509, EduKSX-UI (Baustein `RoleAssignments`).

## Was gebaut wird

| Nr. | Teil | Inhalt | Konzept | Status |
| --- | --- | --- | --- | --- |
| M1 | Schlüssel im Manifest | `access.assignable_roles` annehmen und prüfen, auch solange der eingebundene Core ihn nicht kennt. Eine unbekannte oder ausgeschlossene Rolle weist das ganze Manifest ab. Im Modus der Plattform unzulässig | VM3, VM18 | In Arbeit |
| M2 | Ausgeschlossene Rollen | Zugangsrolle, Rollen ohne Rechte, Plattformrollen, jede Rolle mit einem Recht, das nicht fachlich ist (`category` ungleich `functional`), das keine Person ausüben darf, `sensitive` oder `elevated` ist, zur eingeschränkten Bearbeitung oder zum Halt gehört | VM3 | In Arbeit |
| M3 | Freigabe der Schule | Teil der Berechtigungskonfiguration je Schule und Modul (`ident:access-config`), mit zweiter Person: vergebbare Rollen und Funktionsrollen mit dem Recht zu vergeben. Wer dieses Recht hat oder damit erhält, genehmigt nicht. Ab Werk leer | VM3, VM4, VM16, VM19 | In Arbeit |
| M4 | Bestand | Tabellen `module_assignments`, `role_suspensions`, `module_role_acts` (für die Sichtung), `module_role_traces` (für die Fristen von 12 Monaten) | VM2, VM10, VM13 | In Arbeit |
| M5 | Regeln der Vergabe | nie an sich selbst, nie an Personen mit dem Recht zu vergeben, nie an Lernende und Erziehungsberechtigte, höchstens 12 Monate, zweite Person bei `privileged` oder Freigabe | VM4 bis VM6 | In Arbeit |
| M6 | Aussetzen | Ende und Grund aus der Liste; allein höchstens 30 Tage und einmal in 12 Monaten, sonst bestätigt die Rechteverwaltung, höchstens 90 Tage; Höchstzahl je Person und Tag; Grenzen (a) bis (e) | VM10, VM11 | In Arbeit |
| M7 | Token | Einträge mit `origin` = `module`, Liste `suspended` nur im ID-Token; beides nur für Module, deren freigegebenes Manifest den Schlüssel führt | VM20, VM21 | In Arbeit |
| M8 | Sperrstand | Entzug, Ruhen und Aussetzen sofort; `released.assignable_roles` | VM9, VM19 | In Arbeit |
| M9 | Bestandsabgleich | Modulzuweisung zählt als Zuweisung, eine ausgesetzte Rolle zählt weiter | VM2, VM11 | In Arbeit |
| M10 | Ende von selbst | mit Zugehörigkeit, Konto, Modul der Schule, Kennzeichnung, Freigabe und Ablauf. Gewinnt eine Rolle später weitreichende Rechte, ruhen allein vergebene Zuweisungen bis zur Bestätigung | VM3, VM6 | In Arbeit |
| M11 | Schnittstelle | Personen des Moduls abfragen (höchstens 100 je Abruf, begrenzt, protokolliert), Schritt anstossen, Ergebnis holen | VM7, VM8 | In Arbeit |
| M12 | Bestätigungsseite | Anmeldung mit Passkey bei Ident (höchstens 10 Minuten alt), Zusammenfassung, bestätigen oder abbrechen, zurück zum Modul. Ohne Beleg entsteht nichts | VM7 | In Arbeit |
| M13 | Rechteverwaltung der Schule | bis zum Schulportal (#150) als Befehl `ident:module-role` auf schriftlichen Auftrag: zeigen, genehmigen, ablehnen, entziehen, aufheben, bestätigen, sichten | VM5, VM9, VM13 | In Arbeit |
| M14 | Sichtung | Vorgänge innert 30 Tagen durch eine andere Person ohne das Recht zu vergeben; ohne Sichtung nur noch Entziehen und Aufheben. Meldung an die Schule nur mit der Anzahl | VM13 | In Arbeit |
| M15 | Protokoll und Fristen | Entscheide 5 Jahre, abgewiesene 1 Jahr; Beendetes nach 30 Tagen aus dem Bestand | VM14 | In Arbeit |
| M16 | Mitteilung an die Person | wartet auf den Mailweg (KONZEPT-IDENT EL12) | VM12 | Offen |

## Getroffene Wahl

Gewählt am 23.12.2026 ohne Rückfrage (Auftrag der projektverantwortlichen Person). Jede Wahl ist umkehrbar, solange der
Pull Request nicht gemergt ist.

| Nr. | Frage | Wahl | Status |
| --- | --- | --- | --- |
| W1 | Geltungsbereich bei der Vergabe (VM20, ZU PRÜFEN) | nur die ganze Organisation. Der Baustein der UI fragt keinen Bereich ab, und die Verwaltung eines Moduls wählt so keine Klassen. Eine Rolle, deren Rechte die Organisation als Bereich nicht zulassen, ist nicht vergebbar | Im Test |
| W2 | Wo das Recht zu vergeben steht (VM4) | in der Freigabe der Schule als Liste von Funktionsrollen, geführt als `access.module_roles.assign`. Im Token steht es nicht; das Modul erfährt es aus der Antwort auf den Abruf (403 ohne Recht). Nie vererbt, nie bei einer Funktionsrolle mit Leserecht auf das Sicherheitsprotokoll. `org_admin` erhält es nicht von selbst | Im Test |
| W3 | Sofortiges Aussetzen bei Rollen aus einer Funktion | Der Sperrstand kennt nur ganze Zuweisungen. Beim Aussetzen entwertet Ident darum die Kennung, unter der die Zuweisung im Token dieses Moduls steht, und vergibt eine neue. Die übrigen Rollen dieser Zuweisung sind bis zur nächsten Erneuerung (höchstens 5 Minuten) mit weg. Verworfen: die Zuweisung sperren (nähme alle Rollen für die ganze Dauer), nur auf den Ablauf warten (nicht sofort) | Im Test |
| W4 | Module, die die Schule beim Konto nicht führen (VM8, ZU PRÜFEN) | ausgeschlossen: Hat eine Instanz des Moduls die Form «je Konto» (BA17), ist keine Freigabe möglich. Betrifft heute das Glossary | Im Test |
| W5 | Passkey oder zweiter Faktor (VM7, ZU PRÜFEN) | immer Passkey | Im Test |
| W6 | Genügt der Schlüssel als Zeichen für den Core (VM20, ZU PRÜFEN)? | ja, dazu ein Schalter für die ganze Installation (`IDENT_MODULE_ROLES`, ab Werk aus). Geht ein Modul auf einen älteren Core zurück, meldet sein Steckbrief den Schlüssel nicht mehr; die Rückkehr braucht eine neue Genehmigung des Manifests | Im Test |
| W7 | Fristen von 12 Monaten gegen Löschung nach 30 Tagen (VM5, VM10, VM14) | eigene Spur: Konto der betroffenen Person, Art, Tag und ein Prüfwert mit Schlüssel aus Modul, Schule und Rolle bzw. handelnder Person; ohne Grund, nach 12 Monaten gelöscht, mit dem Konto sofort | Im Test |
| W8 | Höchstzahl Aussetzungen je Person und Tag | 5 je Modul und Schule, einstellbar; danach abgewiesen und dem Betrieb ohne Personenbezug gemeldet | Im Test |
| W9 | «An einem offenen Vorgang beteiligt» (VM11 d) | Solange ein Antrag oder ein ungesichteter Vorgang der handelnden Person offen ist, setzt sie keine Rolle einer Person aus, die genehmigen oder sichten könnte | Im Test |
| W10 | Verlängern | neue Vergabe; die bisherige Zuweisung geht ohne Unterbruch in die neue über und behält ihren Beginn | Im Test |
| W11 | Wartefrist der genehmigenden Person (MX22) | 7 Tage seit Beginn ihrer genehmigenden Funktion; ob zwei Konten derselben Person gehören, prüft der schriftliche Auftrag | Im Test |
| W12 | Anmeldung an der Bestätigungsseite | eigene Anwendung in Zitadel ohne Geheimnis (PKCE), eingetragen als Anwendung des Anmeldedienstes; Zustand in der Datenbank, ein Cookie nur für diese Seite. Anlegen kann sie nur der Betrieb mit der projektverantwortlichen Person | Offen |

## Voraussetzungen vor dem Einschalten

| Punkt | Wer | Status |
| --- | --- | --- |
| Core mit #509 im Modul: Token lesen (`origin`, `suspended`), Anmeldung auch, wenn alle Rollen ausgesetzt sind, Seite der Vergabe | EduKSX-Core | Offen |
| Anwendung «Ident-Bestätigung» in Zitadel | Betrieb mit projektverantwortlicher Person | Offen |
| Mailweg (EL12) für die Mitteilung an die Person | EduKSX-Architektur | Offen |
| Aufgabe und Rechtsgrundlage der Schule, Fristen, Anhörung, Vorabkontrolle (#22) | projektverantwortliche Person | Offen |
| Folgenabschätzung und Verzeichnis von Ident und des Moduls | Ident nachgeführt, Modul offen | In Arbeit |
| Bestätigung der Wahl W1 bis W6 im Architektur-Repository | EduKSX-Architektur | Offen |

## Schnittstelle für Module

Dienst-Token einer Instanz (#91), Scope `ident:access.module-roles`. Das Modul und seine Schulen kommen nur aus dem Token.

| Aufruf | Zweck |
| --- | --- |
| `POST /api/v1/access/module-roles/people` | `organization_id`, `actor` (Kennung der angemeldeten Person), `subjects` (1 bis 100). Antwort: vergebbare Rollen, je Person Rollen mit Herkunft, Gültigkeit, Zustand und möglichen Schritten; Fristen; ob die Sichtung fehlt |
| `POST /api/v1/access/module-roles/steps` | `organization_id`, `actor`, `subject`, `role`, `action` (`assign`, `revoke`, `suspend`, `resume`), dazu `until` und `reason`, `return_path`. Antwort: Adresse der Bestätigungsseite, 10 Minuten gültig |
| `GET /api/v1/access/module-roles/steps/{id}` | Ergebnis in den Worten des Bausteins der UI (`assigned`, `requested`, `revoked`, `suspended`, `resumed`, `cancelled`, `not_possible`, `limit_reached`, `review_pending`, `changed`, `unavailable`) |
