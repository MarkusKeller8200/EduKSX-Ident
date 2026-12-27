#!/usr/bin/env bash
# EduKSX-Ident auf dem eigenen Rechner in Docker bauen und starten (#222), mit Zitadel und erfundenen Konten (README «Lokal
# in Docker»). Der Betrieb auf test und prod läuft nicht über dieses Skript. Unter Windows in der Git Bash.
#
#   bash docker/lokal.sh --ohne-pull    ausgecheckten Stand bauen (auch nicht Committetes), Container ersetzen
#   bash docker/lokal.sh --nur-bauen    nur das Image bauen, die laufenden Container bleiben unberührt
#
# Neusten Stand von GitHub holen und dann starten: docker\aktualisieren.ps1
#
# Vertrag für Werkzeuge, die alle Module gleich bedienen (GitHub-Blueprint, docs/GITHUB-ABLAUF.md §6 «Lokal in Docker»):
# keine Rückfrage, keine Tests, nichts von GitHub holen. Rückgabewert 0 nur bei Erfolg, letzte Zeile dann
# «Bereit: <Adresse> (Stand <Commit>)» bzw. bei --nur-bauen «Gebaut: Stand <Commit>».
#
# Datenbank, Schlüssel und Konten liegen in Docker-Volumes und bleiben erhalten, auch wenn der Start aus einem anderen
# Ordner kommt. Schlägt das Bauen fehl, laufen die bisherigen Container weiter.
set -euo pipefail

# Compose-Projekt und Container der Anwendung heissen gleich
PROJEKT=eduksx-ident
IMAGE=eduksx-ident:lokal
ANMELDUNG=docker/lokal/ausgabe/anmeldung.txt
# Git Bash soll Pfade in Docker-Befehlen nicht in Windows-Pfade umschreiben
export MSYS_NO_PATHCONV=1

fehler() {
    printf '\n[Fehler] %s\n' "$*" >&2
    exit 1
}

dc() { docker compose -p "$PROJEKT" -f compose.yaml "$@"; }

container() { docker container inspect -f "$1" "$PROJEKT" 2> /dev/null || true; }

# Das Portal ist in Zitadel mit seinem Port eingetragen: Ohne Angabe bleibt der des bisherigen Containers
port_uebernehmen() {
    local port
    if [ -n "${IDENT_PORT:-}" ] || grep -qs '^IDENT_PORT=' .env; then
        return 0
    fi
    port="$(container '{{range index .HostConfig.PortBindings "80/tcp"}}{{.HostPort}}{{end}}')"
    if [ -n "$port" ]; then
        export IDENT_PORT="$port"
    fi
}

main() {
    local nur_bauen=nein stand projekt alt neu abgeloest image adresse
    case "${1:-}" in
        --ohne-pull | "") ;;
        --nur-bauen) nur_bauen=ja ;;
        *) fehler "Unbekannte Angabe: $1 (erlaubt: --ohne-pull, --nur-bauen)" ;;
    esac

    cd "$(dirname "${BASH_SOURCE[0]}")/.."
    command -v git > /dev/null || fehler "Git fehlt: https://git-scm.com"
    command -v docker > /dev/null || fehler "Docker fehlt: https://www.docker.com/products/docker-desktop/"
    docker info > /dev/null 2>&1 || fehler "Docker läuft nicht. Bitte Docker Desktop starten."
    stand="$(git rev-parse --short HEAD)"

    # Ein gleichnamiger Container von anderswo könnte Daten enthalten: nie selbst ersetzen
    projekt="$(container '{{index .Config.Labels "com.docker.compose.project"}}')"
    if [ "$nur_bauen" = nein ] && [ -n "$(container '{{.Id}}')" ] && [ "$projekt" != "$PROJEKT" ]; then
        fehler "Es gibt schon einen Container «$PROJEKT», den dieses Skript nicht angelegt hat. Zuerst anhalten und umbenennen: docker rename $PROJEKT $PROJEKT-alt"
    fi

    echo "Image bauen, Stand $(git log -1 --format='%h %s') (beim ersten Mal einige Minuten) …"
    alt="$(docker image inspect -f '{{.Id}}' "$IMAGE" 2> /dev/null || true)"
    # «app» genügt: Die anderen Dienste von Ident benutzen dasselbe Image
    dc build app || fehler "Bauen fehlgeschlagen. Die bisherigen Container bleiben unverändert."
    neu="$(docker image inspect -f '{{.Id}}' "$IMAGE")"

    # Nach --nur-bauen läuft der Container noch mit einem älteren Image als dem zuletzt gebauten
    abgeloest="$(container '{{.Image}}')"
    if [ "$nur_bauen" = ja ]; then
        # Das Image des laufenden Containers nie selbst entfernen: je nach Speicherart lässt Docker das zu
        if [ -n "$alt" ] && [ "$alt" != "$neu" ] && [ "$alt" != "$abgeloest" ]; then
            docker image rm "$alt" > /dev/null 2>&1 || true
        fi
        echo "Gebaut: Stand $stand"
        return 0
    fi

    echo "Container ersetzen …"
    port_uebernehmen
    # Alle Container neu erzeugen: Einige lesen Dateien aus docker/lokal nur beim Start
    if ! dc up -d --no-build --force-recreate --remove-orphans --wait --wait-timeout 600; then
        dc logs --tail=40 zitadel einrichtung app >&2 || true
        fehler "Start fehlgeschlagen, Protokoll oben. Ident braucht die Ports ${IDENT_PORT:-8081}, 8443 und 8083 für sich."
    fi

    # nur die eigenen, abgelösten Images entfernen
    for image in "$alt" "$abgeloest"; do
        if [ -n "$image" ] && [ "$image" != "$neu" ]; then
            docker image rm "$image" > /dev/null 2>&1 || true
        fi
    done

    # Der Ordner kann ein eigener Klon eines Werkzeugs sein, darum auch der Weg über den Container
    if [ -f "$ANMELDUNG" ]; then
        echo "Anmelden (Konten, Einmalpasswörter): $(pwd -W 2> /dev/null || pwd)/$ANMELDUNG"
        echo "Oder anzeigen mit:                   docker exec $PROJEKT cat /schluessel/anmeldung.txt"
    fi
    adresse="$(dc port app 80 | head -n 1)"
    echo "Bereit: http://localhost:${adresse##*:}/portal (Stand $stand)"
}

# In einer Zeile mit exit: Die Datei darf sich ändern, während sie läuft
main "$@"; exit
