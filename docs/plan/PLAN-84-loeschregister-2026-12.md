<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Ident #84 – Löschregister verschlüsseln, getrennt sichern, nach Wiederherstellung anwenden

Grundlage: DB-Standard B3 Nr. 1–4 (EduKSX-Architektur `docs/KONZEPT-DB-GUIDELINE.md`), KONZEPT-SELBSTHOSTING §4.3a,
KONZEPT-NOTFALL (N3), KONZEPT-BESTANDSABGLEICH BA15 und Auflage R8 zu #92. Freigabe Markus 18.12.2026 («Ganz freigeben»).

**Status je Punkt:** Offen, In Arbeit, Im Test, Erledigt.

| Nr. | Punkt | Status |
| --- | --- | --- |
| L1 | **Verschlüsselung je Zeile** mit eigenem Schlüssel `IDENT_DELETION_REGISTER_KEY` (32 Byte, nicht `APP_KEY`), AES-256-GCM über den Encrypter von Laravel: Zeile `enc1:<Nutzlast>`. In Produktion Pflicht. Ältere Klartextzeilen (seit #83) bleiben lesbar; `ident:deletion-register encrypt-legacy` schreibt die Datei einmalig verschlüsselt neu (atomar über eine Zwischendatei, Betreiberkürzel). | Offen |
| L2 | **Zähler in der Datenbank:** Tabelle `ident_state` (eine Zeile): `state_id` (UUID, BA15), `register_entries` (Anzahl Einträge, die diese Datenbank kennt), `register_applied_at`. Jeder neue Registereintrag erhöht den Zähler in derselben Transaktion wie die Löschung. | Offen |
| L3 | **Erkennen eines Zurückspielens:** Hat die Datei mehr Einträge als `register_entries`, stammt die Datenbank aus einer älteren Sicherung (oder ein Commit ist nach dem Eintrag gescheitert). Dann ist das Register «nicht angewendet». | Offen |
| L4 | **Anwenden** `php artisan ident:deletion-register apply [--if-needed]`: liest alle Einträge; für jedes noch vorhandene Konto: Grund `unlinked_expired` und Konto inzwischen verknüpft (`subject` gesetzt) → überspringen (gescheiterter Commit); sonst löschen wie `AccountErasure`, ohne neuen Registereintrag und ohne Ereignisse. Danach `register_entries` = Anzahl der Datei, neue `state_id`, `register_applied_at`. Eintrag im Sicherheitsprotokoll nur mit Anzahlen (gelöscht, übersprungen), keine IDs. | Offen |
| L5 | **Automatisch vor der Annahme von Anfragen:** Prüfung `deletion_register` in `GET /health` (aus eduksx/core, Name im Schema vorgesehen) meldet `fail` (→ 503), solange das Register nicht angewendet, nicht lesbar oder der Schlüssel falsch ist; der Proxy schickt dann keine Anfragen (BETRIEB B1). Der Zeitplan führt `apply --if-needed` jede Minute aus; der Start im Betrieb ruft es nach `migrate` auf (Vorgabe für Operation). | Offen |
| L6 | **Bestandsabgleich (#92, R8):** Der Endpunkt antwortet mit 503, solange L5 `fail` meldet; nach dem Anwenden trägt die Antwort die neue `state_id`. | Offen |
| L7 | **Getrennte Sicherung** (B3 Nr. 2, §4.3a): eigenes restic-Repository für `/opt/eduksx/loeschregister/ident/`, gesichert nach jeder Löschung bzw. mindestens stündlich, Aufbewahrung länger als die Datensicherung, Objektsperre. Umsetzung im Betrieb: neues Issue in MarKusSX-Operation (`triage`). In Ident nur die Vorgabe in BETRIEB.md. | Offen |
| L8 | **Notfall** (N3): Register oder Schlüssel fehlt → `/health` `fail`, kein Start; Ausweg nur über KONZEPT-NOTFALL N3 (neues Register ab Stichtag), Ablauf in BETRIEB.md. | Offen |
| L9 | **Test B3 Nr. 4:** Konten anlegen und löschen, dann eine «ältere Sicherung» nachstellen (Konten und alter Zähler zurück) → `/health` fail, Endpunkt 503 → `apply` → keine registrierten Konten, keine Historie zu ihnen, neue `state_id`, `/health` ok. Dazu: verknüpftes Konto mit `unlinked_expired` bleibt; Klartext- und verschlüsselte Zeilen gemischt; falscher Schlüssel → fail. | Offen |
| L10 | **Abweichung festhalten:** «Nie verknüpfte Konten werden sofort endgültig gelöscht (kein Papierkorb nach B3)» in EduKSX-Architektur (KONZEPT-IDENT, Abweichungen), eigener PR. | Offen |
| L11 | **Doku:** BETRIEB.md (Schlüssel, Sicherung, Start, Notfall), Verzeichnis, DSFA (Risiko Wiederbeleben), CHANGELOG. | Offen |

## Auflagen privacy-reviewer zum Plan (18.12.2026, «mit Auflagen»)

| Nr. | Auflage | Umsetzung | Status |
| --- | --- | --- | --- |
| M1 | Solange nicht angewendet: nur `apply` läuft; Zeitplan, Zustellung (Warteschlange) und API halten an; `apply` verwirft offene Ausgangs-Ereignisse der gelöschten Konten | L4, L5: Sperre `RegisterGuard` in Zeitplan, `Deliverer`, Middleware für `api/*` | Offen |
| M2 | Beim Anwenden Löschereignisse erneut senden (`ident.user.deleted`; bei `unlinked_expired` mit bestätigter Zugehörigkeit `membership.removed`/`role.changed`) | L4 | Offen |
| M3 | Jedes Zurückspielen erkennen, auch ohne neue Löschung: Wächterkennung in Datenbank und Datei | L3 neu: `ident_state.guard_nonce` und Datei `state.json` neben dem Register; weichen sie ab → nicht angewendet | Offen |
| M4 | Datei hat weniger Einträge als der Zähler → `fail`, Ausweg nur N1/N3 | L3, L8 | Offen |
| M5 | Fehlalarm nach gescheitertem Commit in BETRIEB.md und DSFA festhalten, Zähler im Sicherheitsprotokoll | L11 | Offen |
| M6 | Ob Zitadel `user.removed` bei 503 wiederholt: ZU PRÜFEN (auf test) | BETRIEB.md §7 | Offen |
| M7 | Schlüssel getrennt vom Register ablegen (Wiederherstellungsblatt, 1Password), Schlüssel-ID im Präfix; nach `encrypt-legacy` keine Klartextzeilen mehr in Produktion | L1 | Offen |
| M8 | Sicherung nach jeder Löschung (nicht nur stündlich) | L7 (Operation) | Offen |
| M9 | `apply` je Konto eine Transaktion; Zähler und `state_id` erst am Schluss; Anwenden gilt als Vorfall (NOTFALL §4) | L4 | Offen |
| M10 | Löschungen von Zugehörigkeiten und Rollen stehen nicht im Register (B3 Nr. 1 abgleichen); Schutz über M3 | Hinweis, Architektur | Offen |

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung Plan Ident #84 (Löschregister verschlüsseln, sichern, anwenden)

Stand: 18.12.2026, `origin/main`. Issue #84 geschlossen; PR 98 gemergt 2026-12-18T12:57:33Z.

**Einstufung: Plan** (Umsetzungsplan mit Auflagen). Inhalt als Konzept steht im Repo: Architektur `KONZEPT-BESTANDSABGLEICH.md` (BA15, A8), `KONZEPT-IDENT.md` I15; Umsetzung in `docs/BETRIEB.md` (Ident). Der Plan selbst liegt nicht im Repo.

## Punkte L1–L11

| Nr | Punkt | Status heute | Beleg |
|---|---|---|---|
| L1 | Verschlüsselung je Zeile, `enc1:`, `encrypt-legacy` | 🟢 Erledigt | PR 98; `app/Accounts/DeletionRegister.php`, `ManageDeletionRegister.php` |
| L2 | Zähler in `ident_state` | 🟢 Erledigt | Migration `2026_12_18_150000_ident_state.php`, `RegisterGuard.php` |
| L3 | Zurückspielen erkennen | 🟢 Erledigt | `RegisterGuard.php` (Zähler, `guard_nonce`) |
| L4 | `apply` / `--if-needed` | 🟢 Erledigt | `RegisterApplier.php`; Befehl `tick` jede Minute in `routes/console.php` |
| L5 | `/health` fail, API 503, Zeitplan | 🟢 Erledigt | `AppServiceProvider` (Health `deletion_register`), `RequireAppliedRegister.php` |
| L6 | Bestandsabgleich 503, neue `state_id` | 🟢 Erledigt | `AccountStatusController` (`RegisterGuard::stateId()`), PR 100 |
| L7 | Getrennte Sicherung (restic) | In Arbeit | Ident-Vorgabe in `BETRIEB.md` (Verzeichnis `/opt/eduksx/loeschregister/ident/`); Umsetzung Operation #214 offen |
| L8 | Notfall N3 | 🟢 Erledigt | `BETRIEB.md` (Defekt `broken`, Ablauf) |
| L9 | Test Zurückspielen | 🟢 Erledigt | `tests/Feature/DeletionRegisterRestoreTest.php` (9 Tests) |
| L10 | Abweichung festhalten | 🟢 Erledigt | Architektur `KONZEPT-IDENT.md` I15 und Änderungsvermerk 18.12.2026 |
| L11 | Doku | 🟢 Erledigt | `BETRIEB.md`, `CHANGELOG.md`, DSFA, Verzeichnis |

## Auflagen M1–M10

| Nr | Punkt | Status heute | Beleg |
|---|---|---|---|
| M1 | Nur `apply` läuft, Rest hält an | 🟢 Erledigt | `RequireAppliedRegister`, Tests «deliveries/scheduled tasks/operator commands wait» |
| M2 | Löschereignisse erneut senden | 🟢 Erledigt | `RegisterApplier.php` (`ident.user.deleted`, `membership.removed`, `role.changed`) |
| M3 | Wächterkennung | 🟢 Erledigt | `guard_nonce`, Test «guard nonce» |
| M4 | Datei kürzer als Zähler → fail | 🟢 Erledigt | Test «shortened register is broken» |
| M5 | Fehlalarm festhalten | 🟢 Erledigt | `BETRIEB.md` («Fehlalarm nach gescheitertem Commit») |
| M6 | Zitadel `user.removed` bei 503 | Offen | `BETRIEB.md`: ZU PRÜFEN auf test |
| M7 | Schlüssel getrennt, Schlüssel-ID | 🟢 Erledigt | `BETRIEB.md` («Schlüssel ablegen»), `enc1:`-Präfix |
| M8 | Sicherung nach jeder Löschung | In Arbeit | Operation #214 offen |
| M9 | Transaktion je Konto, Vorfall | 🟢 Erledigt | `RegisterApplier.php`, `BETRIEB.md` |
| M10 | Zugehörigkeiten/Rollen nicht im Register | Offen | Hinweis in `BETRIEB.md`; Abgleich mit B3 Nr. 1 in Architektur nicht gefunden |

## Offen oder unklar

- L7/M8: Sicherung wartet auf MarKusSX-Operation #214 (offen).
- M6: Prüfung auf test (Zitadel-Wiederholung).
- M10: Abgleich in Architektur unklar.
- Voraussetzung für Einschalten von #92 (Schalter) ist damit auf Ident-Seite erfüllt, die Sicherung (Operation) fehlt noch.
