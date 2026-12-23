# EduKSX-Ident – Image für den Betrieb (#108; Aufbau wie EduKSX-Registry). Läuft auf test in MarKusSX-Operation
# (Stack eduksx-test/ident, Operation #186): zwei Web-Instanzen hinter dem Proxy, dazu Worker und Planer.
# Build: Composer + Node bauen Abhängigkeiten und Frontend; Laufzeit: PHP 8.5 + Apache.

# Basis-Images mit Digest (#119): jeder Build nimmt dieselbe Basis, neue Stände schlägt Dependabot als PR vor. Composer
# und Node stehen als eigene Stufen, weil Dependabot nur FROM-Zeilen liest, kein «COPY --from=<Image>».

# ---------- Werkzeuge für den Build ----------
FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM node:26-trixie-slim@sha256:a74d637856659a6f5bb7e8e815a0c9c0be1901711ae0d0279c1e8a53e8d0c27e AS node

# ---------- Build ----------
FROM php:8.5-cli@sha256:50449b46baf90d8009a86cfd34d166d89c9a1b04cb44450f9e736dd9bde541bb AS build

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

WORKDIR /app

# PHP-Abhängigkeiten ohne Entwicklungswerkzeuge (eduksx/core kommt aus dem öffentlichen Repo EduKSX-Core)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

# Frontend-Abhängigkeiten (Startseite mit Vite), fest nach package-lock.json
COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund

COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && php artisan package:discover --ansi \
    && npm run build \
    && rm -rf node_modules tests

# ---------- Laufzeit ----------
FROM php:8.5-apache@sha256:482f5e761acf3dae9115046094165205ec33f6492de9d0f1fc714a634f2b2d5e AS app

# libpq/pdo_pgsql: PostgreSQL (auf test und prod dieselbe Datenbank für beide Instanzen, BETRIEB §3).
# Apache-Konfiguration «zz-ident.conf» nach security.conf von Debian laden (sonst gilt «ServerTokens OS»).
# Kopfzeilen, die auch eduksx/core setzt, genau einmal. HSTS nur über HTTPS (hinter dem Proxy: X-Forwarded-Proto).
# Kein Zugriffsprotokoll von Apache, auch nicht das von Debian für Hosts ohne eigenes; sonst bricht der Build ab: Pfade mit Kennungen (z. B. Abfragen der Module) gehören nicht ins Protokoll;
# Laravel protokolliert selbst nach stderr (ohne Inhalte, BETRIEB §11).
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_pgsql \
    && a2enmod rewrite headers \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's#^(\s*CustomLog .*)$#\# \1#' /etc/apache2/sites-available/000-default.conf \
    && a2disconf -q other-vhosts-access-log \
    && ! grep -RE '^\s*(CustomLog|TransferLog)' /etc/apache2/apache2.conf /etc/apache2/conf-enabled/ /etc/apache2/sites-enabled/ \
    && printf '%s\n' \
        'ServerName localhost' \
        'ServerTokens Prod' \
        'ServerSignature Off' \
        '<Directory /var/www/html/public>' \
        '    AllowOverride All' \
        '</Directory>' \
        'Header onsuccess unset X-Content-Type-Options' \
        'Header always set X-Content-Type-Options "nosniff"' \
        'Header onsuccess unset Referrer-Policy' \
        'Header always set Referrer-Policy "strict-origin-when-cross-origin"' \
        'Header onsuccess unset Permissions-Policy' \
        'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=(), usb=()"' \
        'Header onsuccess unset Strict-Transport-Security' \
        'Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains" "expr=%{req:X-Forwarded-Proto} =~ /^https$/ || %{HTTPS} =~ /^on$/"' \
        > /etc/apache2/conf-enabled/zz-ident.conf \
    && apache2ctl -t \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'expose_php=Off' \
        'upload_max_filesize=1M' \
        'post_max_size=2M' \
        'memory_limit=256M' \
        'opcache.enable=1' \
        'opcache.validate_timestamps=0' \
        > "$PHP_INI_DIR/conf.d/ident.ini"

WORKDIR /var/www/html
COPY --from=build --chown=www-data:www-data /app /var/www/html
COPY docker/entrypoint.sh /usr/local/bin/ident-entrypoint
# Ordner für das Löschregister (BETRIEB §10): Ein leeres Docker-Volume übernimmt Eigentümer und Rechte von hier.
RUN chmod +x /usr/local/bin/ident-entrypoint \
    && install -d -o www-data -g www-data -m 700 /var/lib/eduksx/loeschregister/ident

# Stand des Images aus der CI
ARG IDENT_BUILD=""
ARG IDENT_BUILD_DATE=""
ENV IDENT_BUILD=$IDENT_BUILD \
    IDENT_BUILD_DATE=$IDENT_BUILD_DATE

# Die Brücke führt keine Sitzungen (nur API und eine statische Startseite) und versendet keine Mails: «array» speichert
# nichts, auch keine IP-Adressen oder Mailinhalte (Datenminimierung). Das Portal (#150) setzt seine Sitzung selbst, wenn es ein ist.
ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_FORMAT=json \
    SESSION_DRIVER=array \
    SESSION_SECURE_COOKIE=true \
    MAIL_MAILER=array \
    CACHE_STORE=database \
    QUEUE_CONNECTION=database \
    DB_CONNECTION=pgsql

EXPOSE 80
# Lebenszeichen des Containers über /up. Der Proxy prüft je Instanz /health (mit Datenbank, BETRIEB §2).
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);'

ENTRYPOINT ["ident-entrypoint"]
CMD ["apache2-foreground"]
