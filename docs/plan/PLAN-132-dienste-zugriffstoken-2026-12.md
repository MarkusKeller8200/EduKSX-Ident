# Plan: Zugriffstoken für Dienste mit Art und Rechten (#132)

Stand 22.12.2026. Konzept: EduKSX-Architektur `docs/KONZEPT-PLATTFORM.md` S2 («Zusatz mit Ident»),
`docs/KONZEPT-API-GUIDELINE.md` C1 bis C3, `docs/KONZEPT-ROLLEN.md` FP8; Rollenkonzept im Core E36, E47, E60, E61, E64,
E65, E77 j, F11, F12, F14. Gegenstück: Core #417 (`Federation\AccessTokenVerifier`, `Service\IdentServiceTokens`).
Freigabe: Kachel vom 22.12.2026. Ident hat keine Oberfläche (E55): Betreiberbefehle auf schriftlichen Auftrag.

## Ausgangslage (Zitadel v4.22.1, Quelltext geprüft)

| Befund | Folge | Status |
| --- | --- | --- |
| Ein Dienst wählt die Zielgruppe (`aud`) seines Tokens selbst, mit dem Scope `urn:zitadel:iam:org:project:id:<ID>:aud`; Zitadel prüft nicht, ob er darf | Die Zielgruppe belegt keine Berechtigung. Rechte stehen nur in den Claims von Ident | Im Test |
| Die Anfrage an die Brücke nennt weder Zielgruppe noch angeforderte Scopes; `application.client_id` ist der Benutzername des Dienstes, nicht das Zielmodul | Das Zielmodul kommt aus dem Eintrag in Ident. Darum gehört ein Dienstkonto zu genau einem Zielmodul | Im Test |
| `append_claims` darf `scope` setzen; Zitadel schreibt den Claim selbst nicht | Ident liefert `scope` | Im Test, auf test ZU PRÜFEN |
| Das Zugriffstoken eines Dienstes trägt weder `auth_time` noch `nonce`, `amr`, `sid`, `azp` | passt zur Prüfung des Core | Im Test |

## Was gebaut wird

| Nr. | Teil | Inhalt | Status |
| --- | --- | --- | --- |
| D1 | Eintrag `service_grants` | technischer Name, Kennung des Dienstkontos bei Zitadel, Zielmodul, eine Organisation oder die Plattform, Scopes, Gültigkeit, Zustand, handelnde Konten, Kürzel, Auftrag. Kein Geheimnis: Es bleibt bei Zitadel und beim Dienst | Im Test |
| D2 | Vergabe | Antrag und Bestätigung durch eine zweite Person (anderes Konto, anderes Kürzel; E36, F14), Enddatum Pflicht und höchstens 12 Monate (F11), Auftrag Pflicht (F12). Ausser bei rein technischen Rechten zusätzlich die Referenz der Freigabe durch die ADV des Moduls (E36). Mit privilegierten Rechten, also immer im Plattformkontext, höchstens 90 Tage (API C1) | Im Test |
| D3 | Zulässige Rechte | nur Scopes, die das Zielmodul in seinem Steckbrief anbietet (`scopes_offered`). Sein freigegebenes Manifest muss dazu mindestens ein Recht mit gleicher Ressource und `scope_action` führen, und jedes davon muss im Kontext des Eintrags liegen und Dienste zulassen (`actors`), nie `sensitive`, `approval`, `system` oder mit erhöhtem Schutz (E77 j); frischer zweiter Faktor nur im Plattformkontext erlassen (E65). Fehlt etwas davon: abgelehnt. Geprüft beim Antrag, bei der Bestätigung, beim Entsperren und bei jedem Token, ebenso Freigabe der ADV und Höchstdauer: Ein geändertes Manifest weitet nichts aus | Im Test |
| D4 | Claims | nur im Zugriffstoken (`function/preaccesstoken`) eines Dienstkontos mit wirksamem Eintrag: `scope` und entweder `eduksx_roles` mit `organization_id` (dazu nach Vertrag `eduksx_orgs` mit dieser einen Organisation) oder `eduksx_platform`, je mit `actor` = `service` und ohne Rollen. Sonst gar keine Claims | Im Test |
| D5 | Trennung von Personen | Art aus der Anfrage von Zitadel (`user.machine`). Dienstkonten werden nie mit einem Konto verknüpft, Personen erhalten nie `scope` oder `service`. Kein Eintrag für eine Kennung, die zu einem Konto gehört. Keine Claims bei Stellvertretung (`actor` in der Anfrage) | Im Test |
| D6 | Entzug | `suspend` und `revoke` wirken beim nächsten Token, also nach höchstens 5 Minuten; ebenso Ablauf, abgeschaltetes Modul, entfernte Zuordnung der Organisation und ein Scope, den das Modul nicht mehr anbietet | Im Test |
| D7 | Rechte ändern | neuer Antrag; mit der Bestätigung löst er den bisherigen Eintrag ab, nur für dasselbe Ziel. Ein gesperrter Eintrag bekommt keine Nachfolge; entsperren muss eine andere Betreiberperson. Höchstens ein laufender Eintrag je Dienstkonto (Regel der Datenbank); Anträge verfallen nach 30 Tagen | Im Test |
| D8 | Nachvollziehen | jeder Schritt im Sicherheitsprotokoll; auch abgewiesene Ausstellungen (gleiche höchstens einmal je Stunde); letzte Ausstellung nur als Datum (API C1). Beendete Einträge löscht der tägliche Lauf nach 5 Jahren. Morgenbericht: Anzahl offener Anträge und Einträge, die in 30 Tagen enden | Im Test |
| D9 | Einrichtung | Handgriffe in Zitadel (Dienstkonto, JWT, 300 Sekunden, Zielgruppe) und Back-Channel-Adresse je Modul in BETRIEB.md | Im Test |

## Getroffene Wahl

| Frage | Wahl | Status |
| --- | --- | --- |
| Ein Dienst braucht mehrere Module oder Organisationen | je Ziel ein eigenes Dienstkonto: Ein Token, das bei einem Modul ankommt, taugt dann bei keinem anderen | Im Test |
| Rechte als Scopes oder Modulrollen? | Scopes: Der Core wertet bei Diensten nur sie aus (Core #417). Modulrollen und Plattformrollen für Dienste folgen, sobald der Core sie nutzt | Im Test |
| Halbjährliche Überprüfung im Plattformkontext (E41, FP8) | ersetzt durch die Befristung auf 90 Tage: Jede Verlängerung ist ein neuer Antrag mit zweiter Person | Im Test |
| Modul mit mehreren Instanzen | Das Token nennt keine Instanz. Im Plattformkontext muss das Modul darum genau eine eingetragene haben; eine Organisation muss dem Modul zugeordnet sein, und das Modul liefert nur deren Daten | Im Test |
| Modul ohne `scopes_offered` oder ohne freigegebenes Manifest | keine Vergabe: Das Modul muss seine Scopes im Steckbrief nennen und Dienste im Manifest zulassen (heute leer in Glossary und Registry) | Im Test |

## Nicht enthalten

| Punkt | Grund | Status |
| --- | --- | --- |
| Bindung des Tokens an den Absender (DPoP, mTLS) | im API-Standard ZU PRÜFEN | Offen |
| Modul- und Plattformrollen für Dienste | ohne Abnehmer im Core | Offen |
| Dienstkonto in Zitadel anlegen | Zugangsdaten; Handgriff des Betriebs | Offen |
| Prüfung im Core, ob die Organisation des Tokens zur Instanz gehört | Sache des Core; dem Koordinator gemeldet | Offen |
| Jeder Zugriff mit Fachrechten im Protokoll des Moduls (E33); der Core schreibt die erste Nutzung je Stunde | Sache des Core; dem Koordinator gemeldet | Offen |
| Form der Claims für Dienste ohne Rollen in `spec/v2` festhalten | Sache des Architektur-Repositorys; dem Koordinator gemeldet | Offen |

## Prüfung

`privacy-reviewer`, 22.12.2026, zum Plan: «mit Auflagen» (12 Punkte). Eingearbeitet in Regeln, Befehl und Doku. Offen
bleiben die drei letzten Punkte unter «Nicht enthalten»; vor einer produktiven Vergabe an ein Modul mit getrennten
Instanzen muss der erste davon geklärt sein.

Umsetzung, 22.12.2026: `reviewer` und `privacy-reviewer` haben die Umsetzung geprüft; ihre Befunde sind eingearbeitet
(Freigabe und Höchstdauer bei jedem Token, Rechte beider Kontexte, gleiches Ziel bei der Nachfolge, Protokoll der
Ablösung und nach dem Entzug).
