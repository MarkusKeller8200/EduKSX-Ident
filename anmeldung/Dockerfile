# Anmeldeseite von EduKSX: die amtliche «Login V2» von Zitadel v4.22.1 (MIT) mit anpassung.patch und den
# Dateien aus neu/. Der Anmeldedienst selbst bleibt unverändert. Zweck, Betrieb und Aktualisierung: README.md.
#
#   docker build -t eduksx-anmeldung:lokal anmeldung
#   docker build --target pruefen anmeldung              Typen, Regeln und Tests
#
# Eine neue Version von Zitadel: ZITADEL_VERSION und Prüfsumme hier, in compose.yaml und im Betrieb gemeinsam anheben.
ARG ZITADEL_VERSION=v4.22.1

FROM node:24@sha256:94e2ee3f505eff24c7ce2b866a6df9285f9652c42c9beefd1070ec3effc13e1f AS quelle
ARG ZITADEL_VERSION
WORKDIR /quelle
ADD --checksum=sha256:9686e51f8b5e4c49c72cb287a8f74aca3ccf823db47c0e331e346862e7a3761d https://github.com/zitadel/zitadel/archive/refs/tags/${ZITADEL_VERSION}.tar.gz /tmp/zitadel.tar.gz
RUN tar xzf /tmp/zitadel.tar.gz --strip-components=1 --wildcards '*/apps/login' '*/packages' '*/proto' '*/package.json' '*/pnpm-lock.yaml' '*/pnpm-workspace.yaml' \
    && rm /tmp/zitadel.tar.gz
COPY anpassung.patch /tmp/
RUN git apply --verbose /tmp/anpassung.patch
COPY neu apps/login/

# Schnittstelle: fremde Beschreibungen, die Zitadel einbindet (Apache-2.0, BSD-3-Clause), je mit fester Prüfsumme
ADD --checksum=sha256:e79ea741cb605a65e78ca322174764a4af9fde1962c1631e12b84c4934ba9a6c https://raw.githubusercontent.com/googleapis/googleapis/376e6be375320fe2b5c3539e2de10752406fff4b/google/api/annotations.proto proto/google/api/
ADD --checksum=sha256:ead99129aa15dd5f6233942030c72eec33bc0d7b1c7c260dc143293ef66c5b78 https://raw.githubusercontent.com/googleapis/googleapis/376e6be375320fe2b5c3539e2de10752406fff4b/google/api/http.proto proto/google/api/
ADD --checksum=sha256:e2a1ac88c49909d4579bacbb18519085e82da32c2c7bb15c31037f3be19f667f https://raw.githubusercontent.com/googleapis/googleapis/376e6be375320fe2b5c3539e2de10752406fff4b/google/api/field_behavior.proto proto/google/api/
ADD --checksum=sha256:1f8e23ce506c358349d5ce0e54c336e3b2f3bf17c5d9e7d965e24a6e3429c2c9 https://raw.githubusercontent.com/grpc-ecosystem/grpc-gateway/v2.27.3/protoc-gen-openapiv2/options/annotations.proto proto/protoc-gen-openapiv2/options/
ADD --checksum=sha256:ca1833903416822ad9540529f727b0010d77ecaf6987ae8b15f3b6acb005b6e8 https://raw.githubusercontent.com/grpc-ecosystem/grpc-gateway/v2.27.3/protoc-gen-openapiv2/options/openapiv2.proto proto/protoc-gen-openapiv2/options/
ADD --checksum=sha256:68c9625ebe0668605a37670db1759ceb03864bc07c52eee919b049347cbc018c https://raw.githubusercontent.com/bufbuild/protoc-gen-validate/v1.2.1/validate/validate.proto proto/validate/

ENV NEXT_TELEMETRY_DISABLED=1 NEXT_PUBLIC_BASE_PATH=/ui/v2/login CI=true PNPM_HOME=/pnpm PATH=/pnpm:/quelle/packages/zitadel-proto/node_modules/.bin:$PATH
# --ignore-scripts: kein Paket führt beim Installieren eigenen Code aus
RUN npm install --global --ignore-scripts pnpm@10.30.3 \
    && pnpm install --frozen-lockfile --ignore-scripts --filter @zitadel/login... --filter @zitadel/zitadel \
    && rm proto/buf.lock && printf 'version: v2\nmodules:\n  - path: .\n' > proto/buf.yaml \
    && cd packages/zitadel-proto && ../../node_modules/.bin/buf generate ../../proto \
    && cd ../zitadel-client && pnpm run build

FROM quelle AS pruefen
COPY abgeloeste-tests.txt pruefen.mjs /pruefen/
WORKDIR /quelle/apps/login
RUN node_modules/.bin/tsc --noEmit -p tsconfig.build.json && node_modules/.bin/eslint --quiet src && node /pruefen/pruefen.mjs

FROM quelle AS bau
WORKDIR /quelle/apps/login
RUN pnpm run build

# ab hier wie apps/login/Dockerfile von Zitadel
FROM node:24-alpine@sha256:deb5d6677935319519001805859a80efb24b45a7e9e291f574809f3b938eba6f AS anmeldung
WORKDIR /app
RUN addgroup --system --gid 1001 nodejs && adduser --system --uid 1001 nextjs \
    && mkdir -p /.env-file && touch /.env-file/.env && chown -R nextjs:nodejs /.env-file
COPY --from=bau --chown=nextjs:nodejs /quelle/apps/login/.next/standalone ./
COPY --from=quelle /quelle/apps/login/LICENSE /app/LICENSE-zitadel-login
USER nextjs
ENV HOSTNAME=:: PORT=3000 NODE_ENV=production \
    NODE_OPTIONS="--use-openssl-ca --require /app/load-ssl-cert-dir.cjs" SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt \
    ZITADEL_TLS_ENABLED=false OTEL_SERVICE_NAME=zitadel-login OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
HEALTHCHECK --interval=30s --timeout=10s --start-period=5s --retries=3 CMD ["/usr/local/bin/node", "/app/healthcheck.mjs", "/ui/v2/login/ready"]
ENTRYPOINT ["/app/entrypoint.sh", "node", "apps/login/server.js"]
