<img src="docs/icon/eduksx-ident.svg" width="96" height="96" alt="">

# EduKSX-Ident

Ident-Brücke der EduKSX-Plattform (Modul ident): verbindet Zitadel mit den Modulen – Plattform-Claims eduksx_orgs/eduksx_roles, Edulog-Abbildung, Schulzugehörigkeit mit Bestätigung, Ereignisse an die Module – für Schulen, Schulgemeinden und Gemeinden.

## Aufgabe

EduKSX-Ident ist die **Brücke** zwischen Zitadel (Anmeldung) und den Modulen der Plattform (KONZEPT-IDENT im Repo
EduKSX-Architektur, I4 und I14). Zitadel meldet an; Ident entscheidet, zu welchen Organisationen eine Person gehört und
welche Rollen sie in den Modulen hat:

| Aufruf aus Zitadel (Actions v2, signiert) | Pfad | Zweck |
| --- | --- | --- |
| `preuserinfo`, `preaccesstoken` | `POST /api/v1/zitadel/claims` | Claims `eduksx_orgs` und `eduksx_roles` – nur bestätigte Zugehörigkeiten; für Dienste `scope` und die Art `service` (#132) |
| Antwort `RetrieveIdentityProviderIntent` (Login V2) | `POST /api/v1/zitadel/edulog-intent` | Edulog-Attribute abbilden, Lernende und unbekannte Rolle abweisen, Vorschläge anlegen |
| Ereignisse `user.removed`, `user.deactivated`, `user.locked`, `user.human.profile.changed` u. a. (`ident.events.zitadel`) | `POST /api/v1/zitadel/events` | Konto löschen bzw. Ereignisse `ident.user.*` an die Module |

Aus Edulog entsteht nur ein **Vorschlag**; erst ein Organisations-Admin im Portal (bzw. die Plattform mit
`php artisan ident:confirm <id> --role=glossary:reader`) bestätigt. Wer wann bestätigt, abgelehnt oder Rollen
geändert hat, zeigt `php artisan ident:history <id>`. Organisationen mit Kürzeln:
`php artisan ident:organization "Sekundarschule Musterhausen" --alias=SMH --canton=ZH`. Entziehen und Rollen ändern:
`php artisan ident:revoke <id>`, `php artisan ident:roles <id> --set=glossary:editor` (wirkt beim nächsten Token).

**Modulverzeichnis (#8):** Module, die Ereignisse erhalten, werden mit Schlüssel aus dem Modulregister und gültigem
Steckbrief (`/.well-known/eduksx-module.json`) angeschlossen: `php artisan ident:module add glossary --url=https://…`.
Weitere Aktionen: `list`, `show`, `refresh` (täglich geplant), `rotate-key` und `finish-rotation` (Schlüsselwechsel mit
zwei gültigen Schlüsseln), `deactivate`, `activate`. Abrufe nur über HTTPS an öffentliche Adressen
(`IDENT_MODULES_ALLOW_PRIVATE=true` nur in dev).

**Modulliste (#64, S7):** `GET /api/v1/me/modules?organization=<UUID>` mit dem Access-Token der Person
(`Authorization: Bearer …`) liefert die Module für die gemeinsame Kopfzeile (Antwort nach EduKSX-Architektur
`spec/v1/me-modules.schema.json`). Dafür `IDENT_API_AUDIENCE` auf die Projekt-ID in Zitadel setzen; ohne sie antwortet
der Endpunkt mit 503.

**Bestandsabgleich (#92, KONZEPT-BESTANDSABGLEICH):** `POST /api/v1/accounts/status` mit dem Dienst-Token einer
Instanz (#91, Scope `ident:accounts.status`). Die Anfrage enthält höchstens 500 Paare aus `subject` und `organization_id`;
die Antwort liefert je Paar `active`, `unassigned`, `removed` oder `unknown` sowie die `state_id` (Schemas
`spec/v2/account-status-request` und `account-status`). Eingeschaltet wird der Endpunkt mit
`IDENT_ACCOUNTS_STATUS_ENABLED=true`, ohne diese Einstellung antwortet er mit 503.

**Ereignisse an die Module (#9, #10):** Ident meldet Änderungen an Konten, Organisationen, Zugehörigkeiten und Rollen
als signierte CloudEvents (Plattform S4) an die Module, die sie im Steckbrief abonniert haben. Zustellung über die
Warteschlange (`php artisan queue:work`) mit Wiederholungen; `php artisan schedule:work` bzw. Cron für fällige
Wiederholungen und Aufräumen; Übersicht und erneutes Zustellen mit `php artisan ident:events list|retry`. Endgültig
gescheiterte Lösch- und Entzugsereignisse meldet `ident:events report` täglich dem Betrieb (#88, [BETRIEB.md](docs/BETRIEB.md) §8).

Ändernde Befehle verlangen das Kürzel der Betreiberperson (`--operator=mk` oder `IDENT_OPERATOR`) und stehen im
Sicherheitsprotokoll (#77).

**Portal (#150):** Schulen verwalten unter `/portal` Personen, Rollen, Einladungen und die Zuordnung je Modul, der Betrieb
seine Schulen und Module. Laravel mit Inertia, React und `@eduksx/ui`. Ab Werk aus (`IDENT_PORTAL_ENABLED`); Einrichten
und Freischalten je Schule: [docs/BETRIEB.md](docs/BETRIEB.md) §16.

Die angepasste Anmeldeseite (Passkey ohne Eingabe eines Namens, #247) liegt mit eigenem Image in [anmeldung/](anmeldung/README.md).

Edulog wird je Umgebung geschaltet (`IDENT_EDULOG_ENABLED`): auf dev an, produktiv erst nach dem Go.

Die Brücke läuft in zwei Instanzen an derselben Datenbank; der Proxy prüft jede über `GET /health` (nicht `/up`).
Einzelheiten, Migrationsregel und Verhalten bei Totalausfall: [docs/BETRIEB.md](docs/BETRIEB.md) (#62).

## Entwicklung

PHP 8.5, Composer, Node 26. `composer install`, `npm ci`, `npm run build` (prüft auch die Typen), `.env` aus `.env.example`, `php artisan key:generate`, `php artisan migrate --seed`.
Prüfen: `composer ci:check`; PostgreSQL: `DB_CONNECTION=pgsql DB_DATABASE=… composer test`.

### Lokal in Docker

Braucht nur Docker Desktop, weder PHP noch Node noch eine `.env`. Im Ordner des Repositorys bauen und starten, auch nach
jeder Änderung am Code:

```powershell
docker compose up -d --build --wait
```

Den neusten Stand von GitHub holen, das Image neu bauen und den Container ersetzen, in einem Schritt:

```powershell
powershell -ExecutionPolicy Bypass -File docker\aktualisieren.ps1
```

Beides geht auch in der Git Bash: `bash docker/lokal.sh --ohne-pull` baut den ausgecheckten Stand und ersetzt die Container,
`--nur-bauen` baut nur das Image. Diesen Einstieg benutzen auch Werkzeuge, die Zwischenstände von selbst ausrollen.

Das Skript bleibt auf dem ausgecheckten Branch, `-Branch main` wechselt. Mit `-Ordner C:\Pfad` klont es in einen neuen
Ordner. Die Datenbank und eigene Änderungen im Ordner bleiben erhalten.

Danach läuft Ident im Container `eduksx-ident` auf <http://localhost:8081> (nur auf diesem Rechner), das Portal unter <http://localhost:8081/portal>.
Die Datenbank wird beim Start angelegt und nachgeführt; Schlüssel und Datenbankpasswort entstehen beim ersten Start in
einem Docker-Volume.

| Zweck | Befehl |
| --- | --- |
| Protokoll ansehen | `docker compose logs -f app` |
| Anhalten, Daten behalten | `docker compose down` |
| Alles löschen und neu einrichten (neue Einmalpasswörter) | `docker compose down -v`, dann wieder starten |
| Anderer Port für Ident | vor dem ersten Start `IDENT_PORT=8085` in `.env` |

**Anmelden:** Zitadel läuft mit, in derselben Version wie auf test. Beim ersten Start entstehen eine freigeschaltete Schule mit
erfundenen Personen und zwei Konten, die Schule und Betrieb verwalten. Einmalpasswörter, Passkey-Links und die Schritte
stehen in `docker/lokal/ausgabe/anmeldung.txt` (git ignoriert die Datei). Startet ein Werkzeug Ident aus einem eigenen Ordner,
zeigt sie `docker exec eduksx-ident cat /schluessel/anmeldung.txt`. Die Verwaltung verlangt einen Passkey, z. B. mit
Windows Hello. Der Browser warnt einmal vor dem selbst erstellten Zertifikat von `https://localhost:8443`.

Bricht das Einrichten beim ersten Start ab, hilft nur ein Neuanfang mit `docker compose down -v`. Das löscht auch die lokale
Datenbank.

Belegt sind die Ports 8081 (Ident), 8443 (Zitadel) und 8083 (Anmeldeseite). Die lokale Umgebung ruft die Ziele von Ident für
Claims und Ereignisse nicht aus Zitadel auf, und Warteschlange und Planer laufen nicht mit (bei Bedarf
`docker compose exec app php artisan queue:work` bzw. `schedule:work`). Die Schritte für test und prod stehen in
[docs/BETRIEB.md](docs/BETRIEB.md) §16a.

## Mitmachen

Fehler, Verbesserungen und Ideen bitte über die Issue-Formulare melden. Wie Meldungen freigegeben und umgesetzt
werden, steht in [CONTRIBUTING.md](CONTRIBUTING.md) und [docs/GITHUB-ABLAUF.md](docs/GITHUB-ABLAUF.md).
Sicherheitslücken bitte nicht öffentlich melden, sondern wie in [SECURITY.md](SECURITY.md) beschrieben.

## Versionen

Änderungen stehen im [CHANGELOG.md](CHANGELOG.md). Releases entstehen nach Freigabe automatisch (`VERSION`,
Workflow `release.yml`).
