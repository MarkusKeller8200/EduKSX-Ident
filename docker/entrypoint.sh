#!/bin/sh
# Startskript des Containers (#108, Aufbau wie EduKSX-Registry). Läuft bei jedem Start, auch nach jedem Einspielen.
#
#   IDENT_ROLE=web        (Vorgabe) Apache; migriert nur mit IDENT_MIGRATE=true
#   IDENT_ROLE=worker     Warteschlange (command: php artisan queue:work …)
#   IDENT_ROLE=scheduler  Planer (command: php artisan schedule:work)
#
# Zwei Web-Instanzen an derselben Datenbank (BETRIEB §1, B1): Nur eine setzt IDENT_MIGRATE=true. Die andere wartet,
# bis keine Migration mehr aussteht; bis dahin meldet ihr /health ohnehin 503 und der Proxy schickt nichts hin.
# Migrationen sind abwärtsverträglich (B4), die alte Version läuft daneben weiter.
set -e
cd /var/www/html

mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views \
    storage/logs

# Geheimnisse aus Dateien: NAME_FILE=/pfad setzt NAME auf den Inhalt der Datei.
for name in $(env | sed -n 's/^\([A-Z0-9_]*\)_FILE=.*/\1/p' | grep -vx COMPOSE); do
    file="$(printenv "${name}_FILE")"
    if [ -r "$file" ]; then
        value="$(cat "$file")"
        export "$name=$value"
    else
        echo "[ident] ${name}_FILE: Datei nicht lesbar – ${name} bleibt ungesetzt." >&2
    fi
done

ROLE="${IDENT_ROLE:-web}"
case "$ROLE" in web|worker|scheduler) ;; *) echo "[ident] Unbekannte Rolle IDENT_ROLE=$ROLE" >&2; exit 1 ;; esac

# Schlüssel kommen nur aus der Umgebung (Geheimnis-Verwaltung des Betriebs), nie aus dem Image oder einem Volume:
# Alle Instanzen müssen denselben APP_KEY nutzen.
if [ -z "${APP_KEY:-}" ]; then
    echo "[ident] APP_KEY fehlt (als Geheimnis setzen)." >&2
    exit 1
fi

# Löschregister (BETRIEB §4, §10): Ordner muss in allen Instanzen derselbe sein (gemeinsames Volume).
if [ -n "${IDENT_DELETION_REGISTER:-}" ]; then
    ordner="$(dirname "$IDENT_DELETION_REGISTER")"
    mkdir -p "$ordner" 2>/dev/null || true
    if [ "$(id -u)" = "0" ]; then
        chown www-data:www-data "$ordner" && chmod 700 "$ordner"
    fi
    [ -w "$ordner" ] || [ "$(id -u)" = "0" ] || echo "[ident] Löschregister-Ordner nicht beschreibbar – Ident löscht nichts (/health)." >&2
fi

# Datenbank abwarten (höchstens 2 Minuten)
if [ "${DB_CONNECTION:-pgsql}" = "pgsql" ]; then
    i=0
    until php -r '
        $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST") ?: "127.0.0.1", getenv("DB_PORT") ?: "5432", getenv("DB_DATABASE") ?: "ident");
        try { new PDO($dsn, getenv("DB_USERNAME") ?: "", getenv("DB_PASSWORD") ?: "", [PDO::ATTR_TIMEOUT => 3]); } catch (Throwable $e) { exit(1); }
    ' 2> /dev/null; do
        i=$((i + 1))
        [ "$i" -lt 60 ] || { echo "[ident] Datenbank nicht erreichbar." >&2; exit 1; }
        sleep 2
    done
fi

php artisan optimize --no-ansi

# Planer: Geplante Befehle laufen als eigene Prozesse, deren Ausgabe Laravel verwirft. Ihre Protokollmeldungen gehen darum
# über einen eigenen, vererbten Kanal (Dateideskriptor 9) an das Protokoll des Containers (#144). Erst nach «optimize»: Der
# Kanal darf nicht in den Zwischenspeicher der Einstellungen, denn Befehle über `docker exec` haben ihn nicht.
if [ "$ROLE" = "scheduler" ]; then
    exec 9>&2
    export LOG_STDERR_STREAM=php://fd/9
fi

if [ "$ROLE" = "web" ] && [ "${IDENT_MIGRATE:-false}" = "true" ]; then
    php artisan migrate --force --no-ansi
    # Löschregister nach dem Start einmal abgleichen (BETRIEB §10 «Start»); danach jede Minute über den Planer
    if [ -n "${IDENT_DELETION_REGISTER:-}" ] && [ "$(id -u)" = "0" ]; then
        su -s /bin/sh www-data -c 'php artisan ident:deletion-register tick --no-ansi' \
            || echo "[ident] ident:deletion-register tick meldet einen Fehler – siehe /health." >&2
    fi
else
    # Ohne eigene Migration: warten, bis keine mehr aussteht (höchstens 5 Minuten), dann trotzdem starten.
    # Fehlt die Tabelle der Migrationen noch (leere Datenbank), gilt das als «steht aus».
    aussteht() {
        status="$(php artisan migrate:status --no-ansi 2>/dev/null)" || return 0
        # nur die Statusspalte am Zeilenende (Laravel: «… Pending»), nicht Namen von Migrationen
        printf '%s\n' "$status" | grep -Eq '[[:space:]]Pending[[:space:]]*$'
    }
    i=0
    while aussteht; do
        i=$((i + 1))
        [ "$i" -lt 60 ] || { echo "[ident] Migrationen stehen noch aus – Start ohne sie (/health meldet 503)." >&2; break; }
        sleep 5
    done
fi

# worker und scheduler laufen als www-data (user: www-data im Stack); nur als root Rechte nachziehen
if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data storage bootstrap/cache
fi

exec "$@"
