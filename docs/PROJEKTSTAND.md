# EduKSX-Ident – Projektstand

> **Nachtrag 02.01.2027 (unveröffentlicht):** Folge-Issues aus der Architektur gebaut (#244, #245 teilweise, #246, #253, #257, #260, #262), nur mit
> automatischen Tests geprüft. Dazu eduksx/core 0.20.0 und die Prüfung der Adressen von Modulen durch den Core (#266).
> Dazu die Anmeldeseite für die Anmeldung mit Passkey ohne Namen (#247, `anmeldung/`), nur lokal erprobt.
> Offenes steht in [UEBERGABE.md](UEBERGABE.md).

> **Nachtrag 01.01.2027:** Vorabversion 0.5.0-beta.2 für test mit eduksx/core 0.19.0 (#243); vor dem Ausrollen BETRIEB §15a.

> **Nachtrag 28.12.2026 (0.5.0 in Arbeit):** Vorabversion 0.5.0-beta.1 für test mit eduksx/core 0.13.0 (#216), Übertritt
> (#37, #214), Rollen im Modul (#183) und Vorschlägen aus Modulen (#159), die drei Funktionen ab Werk aus. Fertig veröffentlicht
> ist weiterhin 0.4.0. Auch die Vorabversion weist Anwendungen ohne Eintrag immer ab: vor dem Ausrollen die Belege aus BETRIEB §9c (#218).

> **Stand 28.12.2026:** Version 0.4.0 freigegeben (davor 0.2.0), mit der fertigen eduksx/core 0.12.0 (#211)
> und `@eduksx/ui` 0.13.0.
> 0.3.0 ist gebaut und in den Vorabversionen enthalten, aber nie einzeln veröffentlicht. Alle Issues von 0.4.0
> sind geschlossen; ausgerollt wird 0.4.0 erst nach den Belegen aus BETRIEB §9c (#218). Das Portal gehört
> neu zu 0.4.0 und ist ab Werk aus, seine Erprobung mit Zitadel steht aus (#191, 0.6.0). Die Nachträge darunter zeigen den Verlauf.

> Stand 13.11.2026 (23:30): Brücke 0.1 im Pull Request (#2–#6); gegen das PoC-Zitadel (v4.20.3, Login V2, Edulog-Ersatz)
> von Anfang bis Ende geprüft. Als Nächstes: S4-Ereignisse an die Module, Portal für Organisations-Admins.

> Nachtrag 16.12.2026: GitHub-Blueprint 0.12.0 übernommen und Projekt-Icon ergänzt (#39, im PR).

> Nachtrag 18.12.2026: Version 0.2.0 «Core-Umstieg und Konformität» vorbereitet: eduksx/core 0.8 von Packagist,
> Datenklassen, OpenAPI-Vertrag, Protokoll-Maskierung, Wiederholschutz (#54), DSFA-Einschätzung (#42). Offen danach:
> DSFA ausfüllen und Vorabkontrolle (#68), Beobachtung Zitadel auf test (#66, 0.3.0).

> Nachtrag 18.12.2026 (10:00): Folgenabschätzung als Entwurf ausgefüllt (#68, Risiken I1 bis I14); Unterlagen für die
> Vorabkontrolle liegen gemeinsam mit dem Rollenmodell in EduKSX-Core (`docs/vorabkontrolle/`, Core #244).

> Nachtrag 18.12.2026 (02:10): 0.3.0 «Ereignisse an die Module» im PR 73: Modulverzeichnis (#8), Rollen streng (#12),
> Ausgangswarteschlange (#9), Ereignisse (#10), Entziehen und Rollen ändern (#11), traceparent (#51), Modulliste S7
> (#64). Offen in 0.3.0: Beobachtung Zitadel auf test (#66), Anmeldung bei Ausfall der Brücke (#62, eigener Thread).

> Nachtrag 18.12.2026 (15:30): Etappe 3 Teil T1–T4 (#36) im Entwurfs-PR: Register der Rechte, Zuweisungen mit zweiter
> Person, Claim Version 2, Sperr- und Versionsdienst. Braucht eduksx/core `^0.9` (seit
> v0.9.0 vom 18.12.2026). Offen in #36: T5 Herkunft, T6 Zuordnung/Veröffentlichung, T7 Überprüfung, T8 erster
> Organisations-Admin und Plattformrollen. Plan: Projektordner `ident-36/plan-36.md`.

> Nachtrag 22.12.2026: Etappe 3 (#36) mit T5 bis T8 vollständig gebaut, dazu Passkey-Pflicht mit Merkmal, Ausnahmen und
> Stand je Instanz (#118, #130, ab Werk aus). Offen: Erprobung mit Zitadel auf test, Konzept-Nachträge. Vorabversion 0.4.0-beta.1 für test.

> Nachtrag 23.12.2026: Vorabversion 0.4.0-beta.2 für test mit Zugriffstoken für Dienste (#132), Meldungen des Planers
> im Protokoll (#144) und der Tabelle `settings` für den Zeitplan des Core (#147). Danach 0.4.0-beta.3 mit eduksx/core 0.11 (#149),
> 0.4.0-beta.4 mit Zugangsrolle (#161) und fester Organisation je Anwendung (#162)
> 0.4.0-beta.5 mit dem freigegebenen Stand der Rechte (#166) und dem Beginn einer Zuweisung (#168)
> und 0.4.0-beta.6 mit dem Bestandsabgleich je Konto (#169) und ohne Token ohne Rollen (#170),
> danach 0.4.0-beta.7 mit der zweiten Person bei neuen Plattformrechten (#173),
> 0.4.0-beta.8 mit den Anwendungen ohne Eintrag (#174), 0.4.0-beta.9 mit der zweiten Person bei fachlichen Plattformrollen (#177)
> und 0.4.0-beta.10 mit der Kennzeichnung der Zugangsrolle im Manifest und eduksx/core 0.12.0-beta.8 (#180);
> 0.4.0-beta.11 mit eduksx/core 0.12.0-beta.12 und dem Portal, ab Werk aus (#150–#152, #186–#190);
> 0.4.0-beta.12 (25.12.2026) mit der fertigen eduksx/core 0.12.0 (#211).

> Nachtrag 25.12.2026: Testlisten von 0.4.0 bereinigt. 15 Issues geschlossen, offene Belege auf test in #218 (0.5.0); #118 und #63
> neu in 0.5.0, ebenso der Umstieg auf eduksx/core 0.13.0 (#216).

> Nachtrag 23.12.2026 (abends): Portal für Schulen und Betrieb in `main` (#150, #151, #152, #186–#190), ab Werk aus.
> Offen: Erprobung mit Zitadel auf test (#191), Mailversand (#192). Die Fragenliste ist entschieden ([Plan](plan/PLAN-150-portal-2026-12.md) «Entscheide»).

## Umgesetzt

| Bereich | Stand | Seit Version | Konzept |
|---|---|---|---|
| Grundgerüst mit eduksx/core | Erledigt | 0.1.0 | EduKSX-Architektur KONZEPT-IDENT |
| Organisationen, Konten, Zugehörigkeiten | Erledigt | 0.1.0 | KONZEPT-IDENT 2.1, I7, I14 |
| Claims, Edulog-Abbildung, Ereignisse | Erledigt | 0.1.0 | KONZEPT-IDENT 2.2, P4–P6 |
| Umstieg auf eduksx/core 0.8, Datenklassen, OpenAPI-Vertrag, Wiederholschutz | Erledigt | 0.2.0 | Modulvorlage, DB-Standard B2, API-Standard B7 |
| Brücke für zwei Instanzen: Konto-Anlage gegen Gleichzeitigkeit, `/health` für den Proxy, Migrationsregel (#62) | Erledigt | 0.3.0 | VERGLEICH-BRUECKE-AUSFALL-2026-12, [BETRIEB.md](BETRIEB.md) |
| Historie der Zugehörigkeiten (`data_changes`, `ident:history`, #13) | Erledigt | 0.3.0 | DB-Standard A7, B2 |
| Modulverzeichnis mit Steckbrief, SSRF-Schutz (`ident:module`, #8) | Erledigt | 0.3.0 | Plattform S4/S5 |
| Modulrollen streng nach Schema und Steckbrief (#12) | Erledigt | 0.3.0 | oidc-claims.schema.json |
| S4-Ereignisse: Ausgangswarteschlange, Zustellung, Arten (`ident:events`, #9, #10, #51) | Erledigt | 0.3.0 | Plattform S4, SP6 |
| Entziehen und Rollen ändern (`ident:revoke`, `ident:roles`, #11) | Erledigt | 0.3.0 | KONZEPT-IDENT I7 |
| Zuweisungen, Claim Version 2, Sperrstand (#36, T1–T4) | Im Test (PR 104) | 0.4.0 | Rollenkonzept Core 1.28, KONZEPT-IDENT IA1–IA7 |
| Herkunft, Zuordnung je Schule, Überprüfung, Plattformrollen, erster Organisations-Admin (#36, T5–T8) | Im Test | 0.4.0 | Rollenkonzept Core E14, E24, E25, E28, E41, E53, E54 |
| Zugriffstoken für Dienste mit Art und Rechten (#132) | Im Test | 0.4.0 | Plattform S2, API-Standard C1, Rollenkonzept Core E36, E60, E64 |
| Freigegebener Stand der Rechte für den Core (#166) | Im Test | 0.4.0 | KONZEPT-ROLLEN §8k (RO28), KONZEPT-IDENT IA10 |
| Beginn einer Zuweisung im Token (#168) | Im Test | 0.4.0 | KONZEPT-ROLLEN §8h MX22; ab Werk aus |
| Zweite Person bei neuen Rechten und neuer fachlicher Kennzeichnung einer Plattformrolle (#173, #177) | Im Test | 0.4.0 | KONZEPT-ROLLEN §8k FS9 |
| Bestandsabgleich je Konto ohne Organisation (#169) | Im Test | 0.4.0 | KONZEPT-BESTANDSABGLEICH BA17 |
| «Nur Anmeldung», eine Organisation im Token, Name und Adresse nach Freigabe (#170) | Im Test | 0.4.0 | KONZEPT-ANMELDUNG OA4, OA7, FA8; Vermerk «Wahl entfallen» offen bis zur Wahl der Schule (#146) |
| Anwendungen ohne Eintrag, Liste der Anwendungen des Anmeldedienstes (#174) | Im Test | 0.4.0 | KONZEPT-ANMELDUNG §4b OA10; meldet auf test zuerst nur |
| Rollen eines Moduls im Modul vergeben, in Ident gespeichert, samt Seite im Portal (#183) | Im Test | 0.5.0 | KONZEPT-ROLLEN §8m (RO30); ab Werk aus |
| Lokal geführte Rollen eines Moduls als Vorschläge übernehmen (#159) | Im Test | 0.5.0 | KONZEPT-ROLLEN §8n (RO31), KONZEPT-IDENT IA12; ab Werk aus |
| Feste Organisation je Anwendung (#162) | Im Test | 0.4.0 | KONZEPT-ANMELDUNG §4b (AN17: OA2, OA4, OA8) |
| Passkey-Pflicht: Merkmal, Ausnahmen, Stand je Instanz (`ident:passkey`, #118, #130) | Im Test | 0.4.0 | KONZEPT-ANMELDUNG §3d (PP, PM, PD) |
| Besetzung als Stufe (#102) und Halt-Recht mit Meldeaufträgen (#95) | Erledigt | 0.4.0 | KONZEPT-IDENT IA8 (Architektur PR 276), KONZEPT-ROLLEN HI4–HI6, HI12, EA6–EA8 |
| Portal: Personen, Rollen, Import, Einladungen, Zuordnung je Modul, Protokoll, Betreiberbereich (#150–#152, #186–#190) | Erledigt (ab Werk aus), Erprobung offen (#191) | 0.4.0 | KONZEPT-IDENT §3b; [Plan](plan/PLAN-150-portal-2026-12.md) |
| Übertritt, Teile 1 bis 4: Meldung der Registry, Ende der Zuweisungen, Anmeldung ohne Zugehörigkeit, Bestätigung im Portal, Rolle für ein einzelnes Kind (#37) | Im Test (ab Werk aus) | 0.5.0 | KONZEPT-IDENT §3d (UT12, UT14, UT16), IA11, IA13; [Plan](plan/PLAN-37-uebertritt-2026-12.md) |
| Anmeldeseite: Passkey ohne Eingabe eines Namens (#247, `anmeldung/`) | Im Test (nur lokal) | 0.6.0 | KONZEPT-IDENT GS3, GS12, GS13 |
| Basis-Images mit Digest und Dependabot (#119), Blueprint-Abweichungen (#60), eduksx/core 0.10 | Erledigt | 0.3.0 | [BETRIEB.md](BETRIEB.md) §15 |

## Offen bzw. geplant

- Betrieb: Warteschlange (`queue:work`) und Planer (`schedule:work`/Cron) auf test einrichten; in Zitadel die
  Ereignisse aus `ident.events.zitadel` abonnieren
- Portal auf test erproben (#191), Mailversand einschalten und Sammelversand (#192), gemeinsamer Baustein (#193), Baustein `Sitemap` aus EduKSX-UI übernehmen (#193), Konten beim Anmeldedienst löschen (#194)

## Technik

- Laravel 13, PHP 8.5, `eduksx/core`; Portal mit Inertia 3, React 19 und `@eduksx/ui` (`routes/portal.php`, `resources/js`). Routen in `routes/api.php` (`/api/v1/zitadel/*`, signiert).
- Prüfen: `composer ci:check`; PostgreSQL wie im README.
