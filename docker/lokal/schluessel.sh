#!/bin/sh
# Erzeugt beim ersten Start alle Schlüssel für die lokale Umgebung im Volume «schluessel». Vorhandene bleiben.
set -e
cd /schluessel

neu() { [ -s "$1" ] || php -r "$2" > "$1"; }
neu app_key 'echo "base64:".base64_encode(random_bytes(32));'
neu db_password 'echo bin2hex(random_bytes(24));'
neu zitadel_masterkey 'echo bin2hex(random_bytes(16));'
neu zitadel_cookie 'echo bin2hex(random_bytes(32));'
neu zitadel_admin 'echo "Zt-1".bin2hex(random_bytes(8));'

# Zitadel liest Geheimnisse nur aus der Umgebung oder aus Einstellungsdateien
db="$(cat db_password)"
cat > zitadel.yaml <<YAML
Database:
  postgres:
    Host: db
    Port: 5432
    Database: zitadel
    User: { Username: zitadel, Password: "$db", SSL: { Mode: disable } }
    Admin: { Username: ident, Password: "$db", ExistingDatabase: ident, SSL: { Mode: disable } }
YAML
cat > zitadel-steps.yaml <<YAML
FirstInstance:
  Org:
    Human:
      Password: "$(cat zitadel_admin)"
YAML

# Zertifikat für https://localhost: Ident nimmt den Aussteller nur mit https an
if [ ! -s tls.crt ]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 825 -subj '/CN=localhost' -addext 'subjectAltName=DNS:localhost' \
        -addext 'extendedKeyUsage=serverAuth' -keyout tls.key -out tls.crt 2> /dev/null
fi

mkdir -p zitadel && chmod 777 zitadel   # Zitadel (eigener Benutzer) legt hier seine Zugriffstokens ab
