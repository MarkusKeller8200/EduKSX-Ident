# Abgleich der Testlisten für 0.4.0 mit den automatischen Tests (Dezember 2026)

Stand 23.12.2026, Code 829d03a (0.4.0-beta.3). Der Abgleich zeigt, welche Punkte der Testlisten ein automatischer Test
belegt und was auf test noch fehlt. Er hakt nichts ab: Das bleibt ein Entscheid der projektverantwortlichen Person.

Status: **Erledigt 🟢** = durch Tests belegt, **Im Test** = nur teilweise belegt oder Probe auf test nötig, **Offen** = nicht belegt.

## Stand 25.12.2026 (0.4.0-beta.12, Core 0.12.0)

Die projektverantwortliche Person hat am 25.12.2026 über die Issues entschieden. Die Abschnitte darunter zeigen die Belege je Punkt
mit Stand 23.12.2026.

| Issue | Beleg oder offener Punkt | Status |
|---|---|---|
| #130, #166, #169, #173, #177 | `PasskeyDutyTest`, `ReleasedStateTest`, `AccountFormTest`, `PlatformGainsTest`, `ClientPermitsTest`; geschlossen | Erledigt 🟢 |
| #161, #162, #180 | `AccessRoleTest`, `ClientBindingsTest` und Anmeldung aus dem Glossary auf test (23.12.2026); geschlossen. Zusatzprobe zu #162 (BETRIEB §9a) in #218 | Erledigt 🟢 |
| #198 | Auf test seit 0.4.0-beta.12 keine Zeile mit IP-Adresse und Pfad; geschlossen | Erledigt 🟢 |
| #36, #132, #168, #203 | Geschlossen; was nur auf test prüfbar ist, steht in #218 (0.5.0), nicht gebaute Teile von #36 in #159 und #160 | Offen |
| #170 | Geschlossen; der Vermerk «Wahl entfallen» kommt mit #146 (0.5.0) | Offen |
| #118, #63 | Nach 0.5.0 verschoben; die Passkey-Pflicht bleibt ausgeschaltet, bis die Proben bestanden sind | Offen |
| #112 | Startseite auf test von der projektverantwortlichen Person geprüft; geschlossen | Erledigt 🟢 |
| #174 | Erprobung des Notzugangs (KONZEPT-ANMELDUNG PP16) im Januar 2027, danach die fertige 0.4.0 | Im Test |

## #29 Rollen-Ausnahme

| Punkt | Beleg | Status |
|---|---|---|
| Entscheid festgehalten | Ausnahme: Ident hat keine eigenen Rollen (UEBERGABE, PROJEKTSTAND) | Erledigt 🟢 |
| Ausnahme im Konformitätstest begründet | `ConformanceTest::test_no_roles_of_its_own` | Erledigt 🟢 |

## #36 Zuweisungen

| Punkt | Beleg | Status |
|---|---|---|
| Ende exakt zum Ablaufzeitpunkt | `RoleAssignmentsTest::test_an_assignment_ends_exactly_at_valid_until`, `…test_requested_and_expired_assignments_never_reach_the_token` | Erledigt 🟢 |
| Stellvertretung bei sensibler Rolle braucht zweite Person | Sensible Rolle: `RoleAssignmentsTest::test_a_normal_assignment_is_effective_and_a_sensitive_one_needs_a_second_person`. Eine Stellvertretung durch die Vergabestelle ist eine Zuweisung nach denselben Regeln (E30). Ein eigener Test mit einer Stellvertretung fehlt; Delegation durch die Inhaberin oder den Inhaber gibt es in Ident nicht | Im Test |
| Claim nur mit Modulrollen aus der veröffentlichten Zuordnung, mit Zielorganisation und Quellrolle | `RoleAssignmentsTest::test_claim_v2_holds_one_module_and_one_organization_and_passes_the_core`, `AccessConfigurationsTest::test_published_mapping_reaches_token_and_module_with_the_same_version` | Erledigt 🟢 |
| Sperre wirkt im angebundenen Modul, verlorene Meldung wird beim Abgleich erkannt | Seite Ident: `RoleAssignmentsTest::test_access_state_is_scoped_to_the_instance_and_follows_since`. Wirkung im Modul nur auf test | Im Test |
| Reguläre Änderung wirkt spätestens nach 5 Minuten | Hängt an der Tokenlaufzeit in Zitadel (BETRIEB); nur auf test | Im Test |
| Übernahme lokaler Zuweisungen ohne Rechteausweitung, gleiche Entscheidung wie lokal | Gleiche Entscheidung (R44): `RoleAssignmentsTest::test_claim_v2_…`. Die Übernahme selbst ist in Ident nicht gebaut (#159, `triage`) | Offen |
| Bestehende Mitgliedschaften werden migriert | `RoleAssignmentsTest::test_migration_gives_confirmed_admins_org_admin` (Organisations-Admins) | Erledigt 🟢 |
| Token für Modul A ohne Einträge von Modul B; nur ein Modul und eine Organisation (E22, E23, zwei Punkte) | `RoleAssignmentsTest::test_claim_v2_…` prüft, dass nur das anfragende Modul im Claim steht | Erledigt 🟢 |
| Person in zwei Organisationen erhält nur die Rollen der angeforderten | Logik: `RoleAssignmentsTest::test_claim_v2_…`. Zitadel gibt den angeforderten Scope nicht an die Brücke weiter; Lösung in #146 | Im Test |
| Bestätigung eines Edulog-Vorschlags verlangt einen Geltungsbereich | Zuweisungen ohne Geltungsbereich werden abgewiesen (`RoleAssignmentsTest::test_pupil_and_relation_scopes_and_foreign_organization_scope_are_rejected`). Einen Vorschlag für eine Funktionsrolle gibt es in Ident noch nicht, nur für die Zugehörigkeit (#160, `triage`) | Offen |
| `pupil` und `relation` nie im Token (E45) | derselbe Test: solche Zuweisungen entstehen nicht | Erledigt 🟢 |
| Plattformrolle mit zweiter Person, höchstens 12 Monate (E41) | `PlatformAssignmentsTest::test_second_person_with_own_account_and_own_operator_id` | Erledigt 🟢 |

## #130 Stand der Passkey-Durchsetzung je Instanz

Hauptbeleg: `PasskeyDutyTest::test_state_per_instance_steers_delivery_and_never_stops_silently`.

| Punkt | Beleg | Status |
|---|---|---|
| Übersicht je Instanz, auch «kennt die Pflicht nicht» und «nicht erreichbar seit …» | «setzt die Pflicht durch» und «nicht erreichbar seit» im Hauptbeleg, «kennt die Pflicht nicht» in der Ausgabe des Befehls (`PasskeyDutyTest`) | Erledigt 🟢 |
| Merkmal bei `off` nicht, bei `ready` und `on` geliefert | alle drei Stände geprüft | Erledigt 🟢 |
| Nicht erreichbar behält den Stand; Stopp erst nach zwei Lesungen | geprüft, mit 15 Minuten Abstand | Erledigt 🟢 |
| Meldung bei Wechsel weg von `on` | Eintrag `lowered` in `passkey_alerts` | Erledigt 🟢 |

## #132 Zugriffstoken für Dienste

| Punkt | Beleg | Status |
|---|---|---|
| `scope` nur mit zugewiesenen Rechten, `actor` = `service` (zwei Punkte) | `ServiceTokensTest::test_service_receives_only_assigned_scopes_and_the_actor` | Erledigt 🟢 |
| Personen erhalten nie `scope` oder `actor` = `service` | `ServiceTokensTest::test_persons_and_services_never_mix` | Erledigt 🟢 |
| Laufzeit höchstens 5 Minuten; Back-Channel-Adresse je Modul (zwei Punkte) | Einstellungen in Zitadel, nicht im Code | Im Test |
| Dienst ruft auf test die API eines Moduls auf | braucht ein Zielmodul mit Rechten für Dienste | Offen |
| Abmelden bei Ident beendet auf test die Sitzung im Modul | hier nicht geprüft | Offen |

## #118 Passkey-Pflicht

| Punkt | Beleg | Status |
|---|---|---|
| Ohne Passkey nach der Frist keine Anmeldung; Token belegt Passkey; Lernende unverändert | Erprobung mit Zitadel und Passkey durch die projektverantwortliche Person | Offen |
| PL-O5 geprüft und im Konzept eingetragen | Nach Dokumentation geprüft (PRUEFUNG-118, Abschnitt 5); laut KONZEPT-ANMELDUNG §3e bleibt PL-O5 offen, Erprobung am Schulgerät fehlt | Im Test |
