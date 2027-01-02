# Anmeldeseite von EduKSX (#247)

Die amtliche Anmeldeseite «Login V2» von Zitadel v4.22.1 (MIT), angepasst für KONZEPT-IDENT GS3, GS12 und GS13. Der Anmeldedienst
selbst bleibt unverändert.

| Anpassung | Status |
|---|---|
| «Mit Passkey anmelden» ohne Eingabe eines Namens, auch für Lernende. Die Person bestätigt zweimal, weil der Anmeldedienst sie vor der eigentlichen Prüfung kennen muss | Im Test |
| Antwort und Antwortzeit hängen in keinem Schritt davon ab, ob es ein Konto gibt | Im Test |
| Gestaltung und Texte sind immer jene der Plattform; aus einer Eingabe wird nie eine Organisation abgeleitet | Im Test |
| Keine Anmeldenamen und Adressen im Protokoll der Seite | Im Test |
| Selbstregistrierung gesperrt, auch wenn der Anmeldedienst sie zuliesse | Im Test |

Geprüft ist alles nur lokal, mit derselben Version des Anmeldedienstes wie auf test, erfundenen Konten und einem nachgebildeten Passkey.

## Bauen

```bash
docker build -t eduksx-anmeldung:lokal .        # Image
docker build --target pruefen .                 # Typen, Regeln und alle Tests
```

`anpassung.patch` ändert bestehende Dateien, `neu/` ergänzt oder ersetzt ganze Dateien. `abgeloeste-tests.txt` nennt die Tests des Herstellers,
die das Verhalten ab Werk verlangen; `pruefen.mjs` bricht ab, wenn ein anderer Test scheitert oder einer davon doch besteht.

## Einstellungen

Wie das amtliche Image (`ZITADEL_API_URL`, `ZITADEL_SERVICE_USER_TOKEN_FILE` …), dazu:

| Variable | Standard | Bedeutung |
|---|---|---|
| `EDUKSX_ANSWER_MS` | 3000 | Dauer jeder Ablehnung in Millisekunden. Muss klar über der Dauer eines richtigen Passworts auf diesem Server liegen, auch unter Last; vor dem Einsatz dort messen |
| `EDUKSX_PASSWORD_SLOTS` | Kerne minus 1, mindestens 2 | So viele Passwörter prüft die Seite gleichzeitig, weitere warten der Reihe nach |
| `EDUKSX_ALLOW_REGISTER` | aus | `true` erlaubt die Selbstregistrierung |

## Betrieb

| Schritt | Status |
|---|---|
| Version des Anmeldedienstes und der Anmeldeseite immer gemeinsam anheben | Offen |
| Anmeldedienst: `ZITADEL_SYSTEMDEFAULTS_TARPIT_MAXDURATION=0s`; die Bremse übernimmt der Proxy | Offen |
| Proxy: Anfragen je Adresse begrenzen, für die Anmeldeseite und den Anmeldedienst | Offen |
| Proxy: `/ui/login/` (alte Seiten des Anmeldedienstes) und `/ui/v2/login/otel-test` sperren | Offen |
| Proxy: von aussen kommende Kopfzeilen `x-zitadel-*` entfernen, `x-forwarded-host` selbst setzen | Offen |
| Proxy: Zugriffsprotokoll ohne den Teil der Adresse nach «?» | Offen |
| Anmeldedienst: LDAP aus lassen; keine Kontosperre nach Fehlversuchen, sondern die Begrenzung am Proxy | Offen |

Läuft die Anmeldeseite in mehreren Instanzen, gelten die Plätze für Passwörter je Instanz.

## Neue Version von Zitadel

1. `ZITADEL_VERSION` und Prüfsumme im `Dockerfile`, in `compose.yaml` und im Betrieb anheben.
2. `docker build --target pruefen .`: Scheitert `git apply`, die Anpassung von Hand nachführen.
3. Neue Seiten und Aktionen der Anmeldeseite auf die Anpassungen oben durchsehen, dann die Testliste auf test wiederholen.

## Testliste auf test (nur erfundene Konten)

- [ ] Anmeldung mit Passkey ohne Namen: Windows Hello, iPhone oder iPad mit Safari, Android, Sicherheitsschlüssel
- [ ] dasselbe mit einem erfundenen Konto einer lernenden Person
- [ ] Passkey abbrechen, danach Anmeldung mit Name und Passwort
- [ ] Passwort zurücksetzen und Einladung mit Einrichten eines Passkeys
- [ ] Antworten und Antwortzeiten mit und ohne Konto vergleichen, auch unter Last
- [ ] Anmeldung über Edulog, sofern auf test eingerichtet
- [ ] Die Seite zeigt nirgends «Zitadel» und immer die Gestaltung der Plattform

Nicht geprüft sind Gerätecodes («device»), SAML und Einmalcodes; sie bleiben bis dahin ausgeschaltet.
