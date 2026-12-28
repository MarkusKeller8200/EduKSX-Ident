# Plan: Rollen eines Moduls im Modul vergeben, in Ident speichern (#183)

Stand 28.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8m (RO30, VM1 bis VM23), Schemas
`module-manifest`, `access-state`, `oidc-claims`. Freigabe für 0.5.0: Kachel vom 23.12.2026, Umsetzung bestätigt am
28.12.2026. Die Arbeit aus PR 195 steht seit dem 28.12.2026 auf eduksx/core 0.13.0. Gegenstücke: EduKSX-Core #509, EduKSX-UI (Baustein `RoleAssignments`).

## Was gebaut wird

| Nr. | Teil | Inhalt | Konzept | Status |
| --- | --- | --- | --- | --- |
| M1 | Schlüssel im Manifest | `access.assignable_roles` annehmen; geprüft wird er vom Core (ab 0.13.0). Eine unbekannte oder ausgeschlossene Rolle weist das ganze Manifest ab. Im Modus der Plattform unzulässig | VM3, VM18 | Im Test |
| M2 | Ausgeschlossene Rollen | Zugangsrolle, Rollen ohne Rechte, Plattformrollen, jede Rolle mit einem Recht, das nicht fachlich ist (`category` ungleich `functional`), das keine Person ausüben darf, `sensitive` oder `elevated` ist, zur eingeschränkten Bearbeitung oder zum Halt gehört, und jede Rolle, die eine Funktion der Governance erhält, auch wenn andere sie ebenfalls erhalten (RU5, wie im Core) | VM3 | Im Test |
| M3 | Freigabe der Schule | Teil der Berechtigungskonfiguration je Schule und Modul (`ident:access-config`), mit zweiter Person: vergebbare Rollen und Funktionsrollen mit dem Recht zu vergeben. Wer dieses Recht hat oder damit erhält, genehmigt nicht. Ab Werk leer | VM3, VM4, VM16, VM19 | Im Test |
| M4 | Bestand | Tabellen `module_assignments`, `role_suspensions`, `module_role_acts` (für die Sichtung), `module_role_traces` (für die Fristen von 12 Monaten) | VM2, VM10, VM13 | Im Test |
| M5 | Regeln der Vergabe | nie an sich selbst, nie an Personen mit dem Recht zu vergeben, nie an Lernende und Erziehungsberechtigte, höchstens 12 Monate, zweite Person bei `privileged` oder Freigabe | VM4 bis VM6 | Im Test |
| M6 | Aussetzen | Ende und Grund aus der Liste; allein höchstens 30 Tage und einmal in 12 Monaten, sonst bestätigt die Rechteverwaltung, höchstens 90 Tage; Höchstzahl je Person und Tag; Grenzen (a) bis (e) | VM10, VM11 | Im Test |
| M7 | Token | Einträge mit `origin` = `module`, Liste `suspended` nur im ID-Token; beides nur für Module, deren freigegebenes Manifest den Schlüssel führt | VM20, VM21 | Im Test |
| M8 | Sperrstand | Entzug, Ruhen und Aussetzen sofort; `released.assignable_roles` | VM9, VM19 | Im Test |
| M9 | Bestandsabgleich | Modulzuweisung zählt als Zuweisung, eine ausgesetzte Rolle zählt weiter | VM2, VM11 | Im Test |
| M10 | Ende von selbst | mit Zugehörigkeit, Konto, Modul der Schule, Kennzeichnung, Freigabe und Ablauf. Gewinnt eine Rolle später weitreichende Rechte, ruhen allein vergebene Zuweisungen bis zur Bestätigung | VM3, VM6 | Im Test |
| M11 | Schnittstelle | Personen des Moduls abfragen (höchstens 100 je Abruf, begrenzt, protokolliert), Schritt anstossen, Ergebnis holen | VM7, VM8 | Im Test |
| M12 | Bestätigungsseite | Anmeldung mit Passkey bei Ident (höchstens 10 Minuten alt), Zusammenfassung, bestätigen oder abbrechen, zurück zum Modul. Ohne Beleg entsteht nichts | VM7 | Im Test |
| M13 | Rechteverwaltung der Schule | im Schulportal die Seite «Rollen im Modul», dazu die Angaben bei der Person und im eigenen Bereich; die Freigabe der Schule (M3) steht auf der Seite des Moduls. Ohne Portal weiterhin der Befehl `ident:module-role` auf schriftlichen Auftrag | VM5, VM9, VM13 | Im Test |
| M14 | Sichtung | Vorgänge innert 30 Tagen durch eine andere Person ohne das Recht zu vergeben; ohne Sichtung nur noch Entziehen und Aufheben. Meldung an die Schule nur mit der Anzahl | VM13 | Im Test |
| M15 | Protokoll und Fristen | Entscheide 5 Jahre, abgewiesene 1 Jahr; Beendetes nach 30 Tagen aus dem Bestand | VM14 | Im Test |
| M16 | Mitteilung an die Person | wartet auf den Mailweg (KONZEPT-IDENT EL12) | VM12 | Offen |

## Getroffene Wahl

**Bestätigt am 28.12.2026** von der projektverantwortlichen Person: W1 bis W25, KONZEPT-ROLLEN VM22 (a) bis (l) samt Restrisiko und VM23. Eine
Ausnahme: Ob das Vergeben auch in Modulen möglich sein soll, die beim Konto keine Schule führen (W4, VM22 e, heute das Glossary), prüft
EduKSX-Architektur neu; bis dahin bleiben sie ausgeschlossen. «Im Test» in den Tabellen meint die Erprobung, nicht den Entscheid.
Rechtsgrundlage, Fristen und Vorabkontrolle (EduKSX-Architektur #22) sind damit nicht beurteilt.

Gewählt am 23.12.2026 ohne Rückfrage (Auftrag der projektverantwortlichen Person) und im Architektur-Repository geprüft:
übernommen als KONZEPT-ROLLEN VM22. Jede Wahl ist umkehrbar, solange der
Pull Request nicht gemergt ist.

| Nr. | Frage | Wahl | Status |
| --- | --- | --- | --- |
| W1 | Geltungsbereich bei der Vergabe (VM20, ZU PRÜFEN) | nur die ganze Organisation. Der Baustein der UI fragt keinen Bereich ab, und die Verwaltung eines Moduls wählt so keine Klassen. Eine Rolle, deren Rechte die Organisation als Bereich nicht zulassen, ist nicht vergebbar | Im Test |
| W2 | Wo das Recht zu vergeben steht (VM4) | in der Freigabe der Schule als Liste von Funktionsrollen, geführt als `access.module_roles.assign`. Im Token steht es nicht; das Modul erfährt es aus der Antwort auf den Abruf (403 ohne Recht). Nie vererbt, nie bei einer Funktionsrolle mit Leserecht auf das Sicherheitsprotokoll. `org_admin` erhält es nicht von selbst | Im Test |
| W3 | Sofortiges Aussetzen bei Rollen aus einer Funktion | Der Sperrstand kennt nur ganze Zuweisungen. Beim Aussetzen entwertet Ident darum die Kennung, unter der die Zuweisung im Token dieses Moduls steht, und vergibt eine neue. Die übrigen Rollen dieser Zuweisung sind bis zur nächsten Erneuerung (höchstens 5 Minuten) mit weg. Verworfen: die Zuweisung sperren (nähme alle Rollen für die ganze Dauer), nur auf den Ablauf warten (nicht sofort) | Im Test |
| W4 | Module, die die Schule beim Konto nicht führen (VM8, ZU PRÜFEN) | ausgeschlossen: Hat eine Instanz des Moduls die Form «je Konto» (BA17), ist keine Freigabe möglich. Betrifft heute das Glossary. Neu zu prüfen in EduKSX-Architektur (Entscheid 28.12.2026) | Im Test |
| W5 | Passkey oder zweiter Faktor (VM7, ZU PRÜFEN) | immer Passkey | Im Test |
| W6 | Genügt der Schlüssel als Zeichen für den Core (VM20, ZU PRÜFEN)? | ja, dazu ein Schalter für die ganze Installation (`IDENT_MODULE_ROLES`, ab Werk aus). Geht ein Modul auf einen älteren Core zurück, meldet sein Steckbrief den Schlüssel nicht mehr; die Rückkehr braucht eine neue Genehmigung des Manifests | Im Test |
| W7 | Fristen von 12 Monaten gegen Löschung nach 30 Tagen (VM5, VM10, VM14) | eigene Spur: Konto der betroffenen Person, Art, Tag und ein Prüfwert mit Schlüssel aus Modul, Schule und Rolle bzw. handelnder Person; ohne Grund, nach 12 Monaten gelöscht, mit dem Konto sofort | Im Test |
| W8 | Höchstzahl Aussetzungen je Person und Tag | 5 je Modul und Schule, einstellbar; danach abgewiesen und dem Betrieb ohne Personenbezug gemeldet | Im Test |
| W9 | «An einem offenen Vorgang beteiligt» (VM11 d) | Solange ein Antrag oder ein ungesichteter Vorgang der handelnden Person offen ist, setzt sie keine Rolle einer Person aus, die genehmigen oder sichten könnte | Im Test |
| W10 | Verlängern | neue Vergabe; die bisherige Zuweisung geht ohne Unterbruch in die neue über und behält ihren Beginn | Im Test |
| W11 | Wartefrist der genehmigenden Person (MX22) | 7 Tage seit Beginn ihrer genehmigenden Funktion; ob zwei Konten derselben Person gehören, prüft der schriftliche Auftrag | Im Test |
| W12 | Anmeldung an der Bestätigungsseite | eigene Anwendung in Zitadel ohne Geheimnis (PKCE), eingetragen als Anwendung des Anmeldedienstes; Zustand in der Datenbank, ein Cookie nur für diese Seite. Anlegen kann sie nur der Betrieb mit der projektverantwortlichen Person | Offen |

Nachträge aus der Umsetzung und der Prüfung vom 23.12.2026:

| Nr. | Frage | Wahl | Status |
| --- | --- | --- | --- |
| W13 | Wann endet eine laufende Aussetzung? | nur mit ihrer Frist, durch Aufheben, mit der Zugehörigkeit oder dem Konto. Abgeschaltetes Modul, neues Manifest oder zurückgenommene Freigabe beenden sie nie, sonst wirkte die Rolle unbemerkt wieder | Im Test |
| W14 | Abgeschaltetes Modul (Wartung) | Modulzuweisungen bleiben bestehen und geben solange kein Recht. Sie enden erst, wenn keine Instanz des Moduls die Schule mehr führt | Im Test |
| W15 | Ausgesetzte Rollen bei abgeschalteter Vergabe | bleiben ausgesetzt und stehen weiter im ID-Token, sofern das Manifest den Schlüssel führt. Sonst könnte sich eine Person mit lauter ausgesetzten Rollen nicht mehr anmelden (VM11) | Im Test |
| W16 | Laufende Überprüfung (VM11 d) | Solange eine Zuweisung der handelnden Person zum Schuljahreswechsel zu bestätigen ist, setzt sie keine Rolle einer Person aus, die genehmigen oder sichten könnte | Im Test |
| W17 | Nie gesichtete Schritte | nach 12 Monaten ohne Personen; die Sperre der Vergabe bleibt bis zur Sichtung | Im Test |
| W18 | Frist im Protokoll | Entscheide 5 Jahre ab dem Eintrag, nicht ab dem Ende des Kontos | Im Test |
| W19 | Rolle auf der Bestätigungsseite | Schlüssel der Rolle und die Bezeichnungen ihrer Rechte, weil Manifeste keine Namen für Rollen führen | Im Test |
| W20 | Aussetzen ohne vergebbare Rolle (VM10, VM21) | nicht möglich: Das Recht zu vergeben und auszusetzen steht in der Freigabe der Schule, und diese braucht mindestens eine vergebbare Rolle. Bestätigt in VM23 b | Im Test |
| W21 | Rolle, die erst die Schule einer Funktion der Governance zuordnet (VM3, VM11 a) | Aus einer solchen Funktion stammend lässt sie sich bei dieser Person nicht aussetzen. Vergebbar bleibt sie: Sie gibt nur fachliche Rechte, und VM3 schliesst Rollen nach dem Manifest aus | Im Test |

Aus dem Schulportal dazugekommen (28.12.2026, ohne Rückfrage gewählt, umkehrbar):

| Nr. | Frage | Wahl | Status |
| --- | --- | --- | --- |
| W22 | Wer sieht die Seite? | Personen mit dem Recht, Zuweisungen zu lesen, alles; wer nur genehmigt (Schulpräsidium), allein offene Anträge, ruhende Rollen und ungesichtete Schritte | Im Test |
| W23 | Wer sieht den Grund einer Aussetzung? | nur die genehmigenden Stellen, nie die betroffene Person im Portal (VM12), nie Revision und Kontrolle | Im Test |
| W24 | Was gilt als gesichtet? | nur die Schritte, die auf der Seite standen; was seither dazukam, bleibt offen | Im Test |
| W25 | Vergeben und Aussetzen im Portal | nicht möglich, das geht nur im Modul (VM15) | Im Test |

Aus VM22 dazugekommen:

| Nr. | Festlegung | Umsetzung | Status |
| --- | --- | --- | --- |
| VM22 k | Nachweis der Sitzung bei der Abfrage der Personen | Ident hält je Person mit dem Recht zu vergeben, Modul und Schule den Zeitpunkt der letzten Lieferung für ein Zugriffstoken (`module_role_sessions`; Userinfo und Introspection zählen nicht), nur bei eingeschalteter Vergabe. Älter als 15 Minuten zählt er nicht und wird mit dem nächsten Lauf (alle 5 Minuten) gelöscht. Ohne Nachweis dieselbe Antwort wie ohne Recht | Im Test |
| VM22 l | Ausgesetzte Rollen nie im Zugriffstoken und nie nach einem Token-Austausch | Austausch erkennbar an `actor`. Über Userinfo liest sie jeder Inhaber des Zugriffstokens; dieses Restrisiko ist angenommen (Entscheid 28.12.2026). Bis zum Beleg auf test bleibt das Aussetzen mit eigenem Schalter aus (`IDENT_MODULE_ROLES_SUSPENDING`) | Im Test |
| VM22 h | Eine entwertete Kennung wirkt im Modul nie als Entzug der Zugangsrolle | Ident vergibt sofort eine neue Kennung. Dass das Modul das Konto weder ruhen lässt noch sperrt und die Sitzung nicht endgültig beendet, ist mit Core #509 auf test zu belegen | Offen |
| VM22 f | Spur für die Fristen in der Auskunft | `ident:module-role person` nennt Art, Tag und Löschtag, nur aus der auskunftgebenden Schule. Dafür trägt die Spur neu die Art und einen Prüfwert der Schule | Im Test |
| VM23 a | Herkunft einer Modulzuweisung | nur für Module mit dem Schlüssel und bei eingeschalteter Vergabe; nie vergebende Person, Grund, Antrag oder Aussetzung | Im Test |
| VM22 j | Befehl statt Schulportal | nur für die Erprobung mit erfundenen Daten; das Protokoll führt Kürzel des Betriebs und Referenz des Auftrags | Im Test |

## Auflagen der Datenschutzprüfung

Plan am 23.12.2026 geprüft («mit Auflagen» für den Bau, Einschalten nicht freigegeben), Code am selben Tag; die Befunde
zum Code sind behoben und je mit einem Test belegt. Der Bericht ist keine Freigabe.

| Nr. | Auflage | Umsetzung | Status |
| --- | --- | --- | --- |
| 1 | Aussetzung hält auch bei Fehlern und ohne Schalter | Filter in jedem Token, W13 | Im Test |
| 2 | Sperren treffen auch neue Kennungen | jede laufende Kennung wird entwertet | Im Test |
| 3 | Bestätigungsseite | Passkey und Alter der Anmeldung auf dem Server geprüft, gleiche Person, gleicher Browser, einmalig, Regeln neu geprüft, Rückweg nur in das Modul | Im Test |
| 4 | Abfrage der Personen | Schule nur aus dem Dienst-Token, Grenze je Minute und Tag samt handelnder Person, Protokoll ohne abgefragte Personen, unbekannt und fremd gleich | Im Test |
| 5 | Antworten auf das Nötige beschränkt | keine Funktionsrollen, Gründe, Sperren und handelnden Personen | Im Test |
| 6 | Recht zu vergeben je Anfrage prüfen | aus dem Bestand von Ident, nie aus dem Token | Im Test |
| 7 | Module ohne Schule beim Konto | nie freigebbar; ein Wechsel beendet Freigabe und Abfrage sofort | Im Test |
| 8 | Unvereinbarkeiten, Mindestbesetzung, Überprüfung | beide hängen an Rechten, die nach M2 nie vergebbar sind; Überprüfung nach VS9: jede Zuweisung endet nach höchstens 12 Monaten, die Schule sichtet jeden Schritt. Laufende Vergaben stehen im Portal unter «Rollen im Modul» | Im Test |
| 9 | Fristen | Vorgänge 24 Stunden, Beendetes 30 Tage, Anträge 90 Tage, Spur 12 Monate, Protokoll 5 Jahre bzw. 1 Jahr, mit dem Konto sofort | Im Test |
| 10 | Ausgesetzte Rollen nur im Token der Anmeldung | nicht im Zugriffstoken. Userinfo derselben Anwendung ist zulässig (VM22 l), nach einem Token-Austausch fehlt das Feld. Restrisiko angenommen (Entscheid 28.12.2026), das Aussetzen ist bis zum Beleg auf test aus | Im Test |
| 11 | Befehl nur auf Auftrag | Auftrag und Kürzel für jeden Schritt und jede Ansicht, dieselben Prüfungen, keine Sichtung von selbst | Im Test |
| 12 | Auskunft ohne handelnde Personen | nur Angaben der auskunftgebenden Schule | Im Test |

## Unabhängige Prüfung vom 28.12.2026

Zweite Prüfung von Code und Datenschutz nach dem Merge von PR 235, nichts Blockierendes. «Im Test» heisst: behoben und mit
automatischen Tests geprüft, ausser wo etwas anderes steht.

| Nr. | Befund | Umsetzung | Status |
| --- | --- | --- | --- |
| A1 | Zwei gleichzeitige Bestätigungen: Die zweite überschrieb die erste | Bestätigen geht nur, solange der Antrag offen ist | Im Test |
| A2 | Vergabe und Kontosperre konnten sich gegenseitig blockieren, die Sperre ging dabei verloren | gleiche Reihenfolge der Sperren (Konto, dann Sperrstand), die Meldung des Anmeldedienstes wird dreimal versucht. Der Wettlauf selbst ist nicht automatisch getestet | Im Test |
| A3 | Beim Bestätigen einer Aussetzung galten die Grenzen aus VM11 nicht nochmals | Governance, fehlende Rolle und Beteiligung an einem offenen Vorgang werden neu geprüft; der Antrag selbst zählt dabei nicht mit | Im Test |
| A4 | Die betroffene Person sah auf der Seite, wer gehandelt hat, und offene Anträge auf Aussetzen (VM12, VM14) | beides ausgeblendet. Im Protokoll der Schule steht die handelnde Person weiterhin, auch für betroffene Personen mit dem Recht, es zu lesen | Im Test |
| A5 | Eine ausgesetzte Rolle stand gleichzeitig als «Gilt» da, bei ausgeschalteter Vergabe ebenso | Anzeige «Ausgesetzt» bzw. «Wirkt zurzeit nicht» | Im Test |
| A6 | Der Zeitpunkt einer Aussetzung blieb in `assignment_token_ids` über Jahre lesbar | dort steht nun der Beginn der Zuweisung. Dass es einmal eine Aussetzung oder ein Ruhen gab, bleibt am Eintrag erkennbar | Im Test |
| A7 | Bestätigt wurde auch, was sich seit dem Laden der Seite geändert hatte | die Seite schickt einen Prüfwert der gezeigten Rechte mit | Im Test |
| A8 | Wer nur genehmigt, konnte Laufendes entziehen und Aussetzungen aufheben (VM9) | Entziehen braucht im Portal `assignments.revoke`, Aufheben `assignments.create`. Der Befehl zur Erprobung bleibt, wie er war | Im Test |
| A9 | Anträge liessen sich bei ausgeschalteter Vergabe bestätigen | nur noch ablehnen | Im Test |
| A10 | Darf die Person, die einen Schritt als zweite Person bestätigt hat, denselben Schritt sichten (VM13)? Das Konzept sagt es nicht ausdrücklich, heute ist es möglich | ja, bleibt so (Entscheid der projektverantwortlichen Person vom 28.12.2026) | Erledigt 🟢 |
| A11 | Revision, Datenschutz und Informationssicherheit fehlten als Lesende in `DATENSCHUTZ.md` | ergänzt | Im Test |
| A12 | Beim Sperren einer Zuweisung konnte gleichzeitig ihre Kennung im Token wechseln | zuerst den Sperrstand sperren. Der Wettlauf selbst ist nicht automatisch getestet | Im Test |

## Voraussetzungen vor dem Einschalten

| Punkt | Wer | Status |
| --- | --- | --- |
| Core mit #509 im Modul: Token lesen (`origin`, `suspended`), Anmeldung auch, wenn alle Rollen ausgesetzt sind, Seite der Vergabe | EduKSX-Core | Offen |
| Core mit #506 auch in Ident, bevor ein Modul `overview_roles` (§8l RU5) in sein Manifest aufnimmt: Früher wies der Core den Schlüssel ab | Ident, mit #216 (PR 234) | Erledigt 🟢 |
| Anwendung «Ident-Bestätigung» in Zitadel (BETRIEB §9d) | Betrieb mit projektverantwortlicher Person | Offen |
| Erprobung auf test: Bestätigung mit Passkey, sofortige Wirkung im Modul, Ausgesetztes nie im Zugriffstoken und nie nach einem Token-Austausch, Lebensdauer des Zugriffstokens (VM22 l), keine Sperre des Kontos durch eine entwertete Kennung (VM22 h) | Ident mit projektverantwortlicher Person | Offen |
| Mailweg (EL12) für die Mitteilung an die Person | EduKSX-Architektur | Offen |
| Aufgabe und Rechtsgrundlage der Schule, Fristen, Anhörung, Vorabkontrolle (#22) | projektverantwortliche Person | Offen |
| Folgenabschätzung und Verzeichnis von Ident und des Moduls | Ident nachgeführt, Modul offen | In Arbeit |
| Bestätigung von VM22 und VM23, vor dem Aussetzen auch des Restrisikos zu Userinfo (Wahl W1 bis W25, Nachweis der Sitzung, Userinfo, Befehl M13) | projektverantwortliche Person, 28.12.2026 | Erledigt 🟢 |
| Vergeben in Modulen ohne Schule beim Konto, heute das Glossary (W4, VM22 e) | EduKSX-Architektur | Offen |
| Schulportal (#150) statt des Befehls, bevor eine echte Schule damit arbeitet (VM22 j) | Ident; gebaut am 28.12.2026, Erprobung auf test offen | Im Test |

## Schnittstelle für Module

Dienst-Token einer Instanz (#91), Scope `ident:access.module_roles`. Das Modul und seine Schulen kommen nur aus dem Token.

| Aufruf | Zweck |
| --- | --- |
| `POST /api/v1/access/module-roles/people` | `organization_id`, `actor` (Kennung der angemeldeten Person), `subjects` (1 bis 100). Antwort: vergebbare Rollen, je Person Rollen mit Herkunft, Gültigkeit, Zustand und möglichen Schritten; Fristen; ob die Sichtung fehlt |
| `POST /api/v1/access/module-roles/steps` | `organization_id`, `actor`, `subject`, `role`, `action` (`assign`, `revoke`, `suspend`, `resume`), dazu `until` und `reason`, `return_path`. Antwort: Adresse der Bestätigungsseite, 10 Minuten gültig |
| `GET /api/v1/access/module-roles/steps/{id}` | Ergebnis in den Worten des Bausteins der UI (`assigned`, `requested`, `revoked`, `suspended`, `resumed`, `cancelled`, `not_possible`, `limit_reached`, `review_pending`, `changed`, `unavailable`) |

Einzelheiten stehen in [`openapi/ident-v1.json`](../../openapi/ident-v1.json). Für den Core (#509) wichtig:

- Ablauf: Schritt anstossen, Browser zur `url` schicken, Rückkehr auf `return_path` mit `ident_step=<ID>`, Ausgang abholen.
  Die Antwort auf das Anstossen sagt nie, ob der Schritt möglich ist.
- `actor` ist eine Behauptung des Moduls und gibt nur Einblick, nie eine Änderung. Ident antwortet nur, wenn es dieser Person
  für das Modul und die Schule in den letzten 15 Minuten Angaben für ein Zugriffstoken geliefert hat (Typ JWT nötig). Das Modul erneuert das Token
  also vor der Abfrage, wenn die letzte Erneuerung länger her ist; nach 403 höchstens einmal. Restrisiko: Der Nachweis belegt
  eine Lieferung, nicht das Handeln der Person; ein übernommenes Modul kann das Fenster offen halten, solange die Sitzung besteht.
- Die Kennung einer Zuweisung im Token wechselt, wenn eine Rolle ausgesetzt oder ruhend gestellt wird. Module dürfen sie nicht
  als dauerhaften Schlüssel verwenden.
- Die Herkunftsabfrage (`GET /api/v1/access/assignments/{id}`) nennt eine Modulzuweisung mit `origin` = `module`, ohne
  Funktionsrolle (VM23 a), für Hintergrundläufe im Namen der Person. Ausgesetzt, ruhend oder unbekannt: gleich 404.
