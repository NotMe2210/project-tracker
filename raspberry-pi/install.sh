#!/usr/bin/env bash
# =============================================================================
#  Protrac by R3DO – Installation auf einem Raspberry Pi (3B und neuer)
#
#  Richtet Apache + PHP + SQLite ein, kopiert Protrac nach /var/www/protrac,
#  legt die Datenbank außerhalb des Web-Ordners ab (/var/lib/protrac), erstellt
#  config.php mit Passwort-Hash, einen Cronjob für die täglichen Erinnerungen
#  und ein tägliches Backup. Optional: HTTPS per Let's Encrypt.
#
#  Aufruf (auf dem Pi):
#    sudo bash install.sh                       # Installation im Heimnetz
#    sudo bash install.sh --domain tracker.example.de --email du@example.de
#                                               # zusätzlich HTTPS mit eigener Domain
#    sudo protrac-update                        # später: auf neueste Version aktualisieren
#
#  Das Skript kann gefahrlos erneut ausgeführt werden: config.php und die
#  Datenbank bleiben erhalten.
# =============================================================================
set -euo pipefail

REPO_URL="https://github.com/NotMe2210/project-tracker.git"
BRANCH="main"
SRC_DIR="/opt/protrac/src"          # Git-Kopie (Quelle für Updates)
WEB_DIR="/var/www/protrac"          # Was Apache ausliefert
DATA_DIR="/var/lib/protrac"         # SQLite-Datenbank (nicht im Web-Ordner)
BACKUP_DIR="/var/backups/protrac"   # Tägliche Sicherungen
BACKUP_KEEP_DAYS=14
SETTINGS="/etc/protrac/install.conf" # Merkt sich Domain, E-Mail usw. für Updates

DOMAIN=""
EMAIL=""
PASSWORD=""
SOURCE=""
UPDATE_ONLY=0
CHANGE_PW=0
ASSUME_YES=0
WITH_CRON=1
WITH_BACKUP=1

# ---------------------------------------------------------------- Ausgabe
if [ -t 1 ]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; N=$'\e[0m'; else B=""; G=""; Y=""; R=""; N=""; fi
step() { printf '\n%s==> %s%s\n' "$B" "$*" "$N"; }
ok()   { printf '%s✓%s %s\n' "$G" "$N" "$*"; }
warn() { printf '%s!%s %s\n' "$Y" "$N" "$*" >&2; }
die()  { printf '%sFehler:%s %s\n' "$R" "$N" "$*" >&2; exit 1; }

usage() {
  cat <<EOF
Protrac auf dem Raspberry Pi installieren

  sudo bash install.sh [Optionen]

Optionen:
  --domain NAME     Öffentliche Domain (z. B. tracker.example.de) → HTTPS per Let's Encrypt
  --email ADRESSE   E-Mail für Let's Encrypt (nötig mit --domain) und als Push-Kontakt
  --password PW     Anmelde-Passwort setzen (sonst wird es abgefragt)
  --change-password Passwort einer bestehenden Installation neu abfragen und ändern
  --branch NAME     Git-Branch (Standard: main)
  --source ORDNER   Dateien aus diesem Ordner statt von GitHub nehmen
  --update          Nur Dateien aktualisieren (keine Pakete, kein Passwort)
  --no-cron         Keinen Cronjob für Erinnerungen anlegen
  --no-backup       Kein tägliches Backup anlegen
  -y, --yes         Keine Rückfragen; ohne --password wird ein Passwort erzeugt
  -h, --help        Diese Hilfe
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --domain)   DOMAIN="${2:-}"; shift 2 ;;
    --email)    EMAIL="${2:-}"; shift 2 ;;
    --password) PASSWORD="${2:-}"; shift 2 ;;
    --branch)   BRANCH="${2:-}"; shift 2 ;;
    --source)   SOURCE="${2:-}"; shift 2 ;;
    --update)   UPDATE_ONLY=1; shift ;;
    --change-password) CHANGE_PW=1; shift ;;
    --no-cron)  WITH_CRON=0; shift ;;
    --no-backup) WITH_BACKUP=0; shift ;;
    -y|--yes)   ASSUME_YES=1; shift ;;
    -h|--help)  usage; exit 0 ;;
    *) usage; die "Unbekannte Option: $1" ;;
  esac
done

# ---------------------------------------------------------------- Prüfungen
[ "$(id -u)" -eq 0 ] || die "Bitte mit sudo ausführen: sudo bash $0"

# Einstellungen einer früheren Installation übernehmen (Angaben auf der Kommandozeile gehen vor)
if [ -f "$SETTINGS" ]; then
  PREV_DOMAIN=""; PREV_EMAIL=""; PREV_WITH_CRON=1; PREV_WITH_BACKUP=1
  # shellcheck disable=SC1090
  . "$SETTINGS"
  [ -n "$DOMAIN" ] || DOMAIN="$PREV_DOMAIN"
  [ -n "$EMAIL" ] || EMAIL="$PREV_EMAIL"
  [ "$WITH_CRON" -eq 0 ] || WITH_CRON="$PREV_WITH_CRON"
  [ "$WITH_BACKUP" -eq 0 ] || WITH_BACKUP="$PREV_WITH_BACKUP"
fi
command -v apt-get >/dev/null || die "Dieses Skript braucht Raspberry Pi OS / Debian (apt-get)."
if [ -n "$DOMAIN" ] && [ -z "$EMAIL" ]; then die "Für HTTPS mit --domain bitte auch --email angeben."; fi

MODEL="$(tr -d '\0' </proc/device-tree/model 2>/dev/null || true)"
step "Protrac-Installation${MODEL:+ auf: $MODEL}"
. /etc/os-release 2>/dev/null && ok "System: ${PRETTY_NAME:-unbekannt}"

# Bereits installiert? Dann nichts abfragen, was es schon gibt.
HAVE_CONFIG=0; [ -f "$WEB_DIR/config.php" ] && HAVE_CONFIG=1

# ---------------------------------------------------------------- Pakete
if [ "$UPDATE_ONLY" -eq 0 ]; then
  step "Pakete installieren (Apache, PHP, SQLite) – das dauert auf dem Pi 3B ein paar Minuten"
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -q
  apt-get install -y -q --no-install-recommends \
    apache2 libapache2-mod-php php-cli php-sqlite3 php-curl php-mbstring \
    sqlite3 git rsync ca-certificates curl
  ok "Pakete installiert"
fi

command -v php >/dev/null || die "PHP fehlt – bitte ohne --update ausführen."
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "PHP 8.1 oder neuer nötig (gefunden: $(php -r 'echo PHP_VERSION;')). Bitte ein aktuelles Raspberry Pi OS (Bookworm oder neuer) verwenden."
php -m | grep -qi '^pdo_sqlite$' || die "PHP-Erweiterung pdo_sqlite fehlt (Paket php-sqlite3)."
PHP_MM="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
ok "PHP $PHP_MM"

# ---------------------------------------------------------------- Quelle holen
step "Protrac-Dateien holen"
if [ -z "$SOURCE" ]; then
  # Liegt das Skript in einem Protrac-Ordner (raspberry-pi/install.sh)? Dann den nehmen.
  HERE="$(cd "$(dirname "${BASH_SOURCE[0]:-.}")" 2>/dev/null && pwd || true)"
  if [ -n "$HERE" ] && [ -f "$HERE/../index.html" ] && [ -f "$HERE/../api.php" ] && [ "$(cd "$HERE/.." && pwd)" != "$SRC_DIR" ]; then
    SOURCE="$(cd "$HERE/.." && pwd)"
  fi
fi
if [ -n "$SOURCE" ]; then
  [ -f "$SOURCE/index.html" ] && [ -f "$SOURCE/api.php" ] || die "In $SOURCE liegt kein Protrac (index.html/api.php fehlen)."
  ok "Verwende lokalen Ordner: $SOURCE"
else
  if [ -d "$SRC_DIR/.git" ]; then
    git -C "$SRC_DIR" fetch -q origin "$BRANCH"
    git -C "$SRC_DIR" checkout -q -B "$BRANCH" "origin/$BRANCH"
    ok "Aktualisiert: $SRC_DIR"
  else
    mkdir -p "$(dirname "$SRC_DIR")"
    git clone -q --depth 1 --branch "$BRANCH" "$REPO_URL" "$SRC_DIR"
    ok "Heruntergeladen nach $SRC_DIR"
  fi
  SOURCE="$SRC_DIR"
fi
VERSION="$(sed -n 's/.*"version" *: *"\([^"]*\)".*/\1/p' "$SOURCE/version.json" | head -1)"

# ---------------------------------------------------------------- Dateien kopieren
step "Web-Ordner einrichten: $WEB_DIR"
mkdir -p "$WEB_DIR"
# --delete entfernt alte Dateien; config.php und data/ sind ausgenommen und bleiben erhalten.
rsync -a --delete \
  --exclude '.git/' --exclude '.github/' --exclude '.gitignore' \
  --exclude 'config.php' --exclude 'data/' \
  --exclude 'raspberry-pi/' --exclude 'Dockerfile' --exclude 'docker-compose.yml' \
  --exclude 'bump-version.sh' --exclude 'shots/' --exclude '*.md' \
  "$SOURCE/" "$WEB_DIR/"
mkdir -p "$WEB_DIR/data"
cp -f "$SOURCE/data/.htaccess" "$SOURCE/data/index.html" "$WEB_DIR/data/" 2>/dev/null || true
chown -R root:root "$WEB_DIR"
chown www-data:www-data "$WEB_DIR/data"
find "$WEB_DIR" -type d -exec chmod 755 {} +
find "$WEB_DIR" -type f -exec chmod 644 {} +
ok "Protrac ${VERSION:-} kopiert"

mkdir -p "$DATA_DIR"
chown www-data:www-data "$DATA_DIR"
chmod 750 "$DATA_DIR"
ok "Datenbank-Ordner: $DATA_DIR"

# ---------------------------------------------------------------- config.php
if [ "$HAVE_CONFIG" -eq 1 ] && [ -z "$PASSWORD" ] && [ "$CHANGE_PW" -eq 0 ]; then
  ok "config.php vorhanden – Passwort und Einstellungen bleiben unverändert"
else
  step "Anmelde-Passwort festlegen"
  GENERATED=0
  if [ -z "$PASSWORD" ]; then
    if [ "$ASSUME_YES" -eq 1 ] || [ ! -t 0 ]; then
      PASSWORD="$(php -r 'echo substr(strtr(base64_encode(random_bytes(24)), "+/=", "kpz"), 0, 20);')"; GENERATED=1
    else
      while :; do
        read -r -s -p "Passwort für Protrac (mind. 10 Zeichen): " PASSWORD; echo
        [ "${#PASSWORD}" -ge 10 ] || { warn "Zu kurz – bitte mindestens 10 Zeichen."; continue; }
        read -r -s -p "Passwort wiederholen: " P2; echo
        [ "$PASSWORD" = "$P2" ] && break
        warn "Die Eingaben stimmen nicht überein."
      done
    fi
  fi
  [ "${#PASSWORD}" -ge 10 ] || die "Das Passwort muss mindestens 10 Zeichen haben."
  CONTACT=""; [ -n "$EMAIL" ] && CONTACT="mailto:$EMAIL"
  # Hash und Datei mit PHP erzeugen – das Passwort taucht so in keiner Prozessliste auf.
  PT_PW="$PASSWORD" PT_DSN="sqlite:$DATA_DIR/tracker.sqlite" PT_CONTACT="$CONTACT" php -r '
    $c = ["password_hash" => password_hash(getenv("PT_PW"), PASSWORD_DEFAULT), "db_dsn" => getenv("PT_DSN")];
    if (getenv("PT_CONTACT")) $c["push_contact"] = getenv("PT_CONTACT");
    echo "<?php\n// Protrac – erstellt vom Raspberry-Pi-Installer (" . date("Y-m-d") . ")\n",
         "// Passwort ändern: sudo protrac-update --change-password\n",
         "return " . var_export($c, true) . ";\n";' >"$WEB_DIR/config.php.new"
  mv "$WEB_DIR/config.php.new" "$WEB_DIR/config.php"
  ok "config.php geschrieben (nur der Hash des Passworts wird gespeichert)"
fi
chown root:www-data "$WEB_DIR/config.php"
chmod 640 "$WEB_DIR/config.php"

# ---------------------------------------------------------------- PHP & Apache
step "PHP und Apache konfigurieren"
for sapi in apache2 cli; do
  d="/etc/php/$PHP_MM/$sapi/conf.d"
  [ -d "$d" ] || continue
  cat >"$d/99-protrac.ini" <<'EOF'
; Protrac: Datenstände bis 20 MB annehmen
post_max_size = 24M
upload_max_filesize = 24M
memory_limit = 256M
expose_php = Off
EOF
done

SERVER_NAME="${DOMAIN:-$(hostname).local}"
cat >/etc/apache2/sites-available/protrac.conf <<EOF
# Protrac by R3DO – erstellt vom Raspberry-Pi-Installer
<VirtualHost *:80>
    ServerName $SERVER_NAME
    ServerAlias $(hostname) localhost
    DocumentRoot $WEB_DIR

    <Directory $WEB_DIR>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    <Directory $WEB_DIR/data>
        Require all denied
    </Directory>

    # App-Hülle immer frisch prüfen, damit Updates sofort ankommen
    <FilesMatch "^(index\.html|sw\.js|version\.json|changelog\.json|manifest\.webmanifest)$">
        Header set Cache-Control "no-cache"
    </FilesMatch>
    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "same-origin"

    ErrorLog \${APACHE_LOG_DIR}/protrac-error.log
    CustomLog \${APACHE_LOG_DIR}/protrac-access.log combined
</VirtualHost>
EOF

# Wenig RAM (Pi 3B: 1 GB) – Zahl der Apache-Prozesse begrenzen
cat >/etc/apache2/conf-available/zz-protrac-pi.conf <<'EOF'
# Protrac: schlanke Apache-Einstellungen für den Raspberry Pi
ServerTokens Prod
ServerSignature Off
<IfModule mpm_prefork_module>
    StartServers            2
    MinSpareServers         2
    MaxSpareServers         4
    MaxRequestWorkers       20
    MaxConnectionsPerChild  500
</IfModule>
EOF

a2enmod -q headers alias >/dev/null
a2enconf -q zz-protrac-pi >/dev/null  # zz: nach security.conf laden, damit ServerTokens greift
a2dissite -q 000-default >/dev/null 2>&1 || true
a2ensite -q protrac >/dev/null
apache2ctl configtest >/dev/null 2>&1 || { apache2ctl configtest; die "Apache-Konfiguration fehlerhaft."; }
systemctl enable -q apache2
systemctl restart apache2
ok "Apache läuft (Site: /etc/apache2/sites-available/protrac.conf)"

# Datenbank anlegen und prüfen (läuft als www-data, wie später der Webserver)
if runuser -u www-data -- php "$WEB_DIR/api.php" push-run >/dev/null 2>&1; then
  ok "Datenbank bereit: $DATA_DIR/tracker.sqlite"
else
  warn "Erster Testlauf von api.php fehlgeschlagen – Details: sudo runuser -u www-data -- php $WEB_DIR/api.php push-run"
fi

# ---------------------------------------------------------------- Cron & Backup
if [ "$WITH_CRON" -eq 1 ]; then
  cat >/etc/cron.d/protrac <<EOF
# Protrac: tägliche Erinnerungen (Web-Push) – alle 5 Minuten prüfen
*/5 * * * * www-data /usr/bin/php $WEB_DIR/api.php push-run >/dev/null 2>&1
EOF
  chmod 644 /etc/cron.d/protrac
  ok "Cronjob für Erinnerungen: /etc/cron.d/protrac"
else
  rm -f /etc/cron.d/protrac
fi

if [ "$WITH_BACKUP" -eq 1 ]; then
  mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"
  cat >/etc/cron.daily/protrac-backup <<EOF
#!/bin/sh
# Protrac: tägliche Sicherung der Datenbank, $BACKUP_KEEP_DAYS Tage aufbewahren
DB="$DATA_DIR/tracker.sqlite"
[ -f "\$DB" ] || exit 0
sqlite3 "\$DB" ".backup '$BACKUP_DIR/tracker-\$(date +%F).sqlite'"
find "$BACKUP_DIR" -name 'tracker-*.sqlite' -mtime +$BACKUP_KEEP_DAYS -delete
EOF
  chmod 755 /etc/cron.daily/protrac-backup
  ok "Tägliches Backup nach $BACKUP_DIR ($BACKUP_KEEP_DAYS Tage)"
else
  rm -f /etc/cron.daily/protrac-backup
fi

mkdir -p "$(dirname "$SETTINGS")"
cat >"$SETTINGS" <<EOF
# Protrac-Installer: gemerkte Einstellungen für Updates
PREV_DOMAIN="$DOMAIN"
PREV_EMAIL="$EMAIL"
PREV_WITH_CRON=$WITH_CRON
PREV_WITH_BACKUP=$WITH_BACKUP
EOF
chmod 600 "$SETTINGS"

# ---------------------------------------------------------------- Update-Befehl
cat >/usr/local/sbin/protrac-update <<EOF
#!/usr/bin/env bash
# Protrac auf die neueste Version bringen (Daten und Passwort bleiben erhalten)
set -euo pipefail
[ "\$(id -u)" -eq 0 ] || exec sudo "\$0" "\$@"
if [ ! -d "$SRC_DIR/.git" ]; then
  mkdir -p "$(dirname "$SRC_DIR")"
  git clone -q --depth 1 --branch "$BRANCH" "$REPO_URL" "$SRC_DIR"
fi
git -C "$SRC_DIR" fetch -q origin "$BRANCH"
git -C "$SRC_DIR" checkout -q -B "$BRANCH" "origin/$BRANCH"
exec bash "$SRC_DIR/raspberry-pi/install.sh" --update --source "$SRC_DIR" --branch "$BRANCH" "\$@"
EOF
chmod 755 /usr/local/sbin/protrac-update
ok "Update-Befehl: sudo protrac-update"

# ---------------------------------------------------------------- HTTPS
if [ -n "$DOMAIN" ]; then
  step "HTTPS für $DOMAIN einrichten (Let's Encrypt)"
  if [ "$UPDATE_ONLY" -eq 0 ] || ! command -v certbot >/dev/null; then
    apt-get install -y -q --no-install-recommends certbot python3-certbot-apache
  fi
  if certbot --apache -n --agree-tos -m "$EMAIL" -d "$DOMAIN" --redirect --keep-until-expiring; then
    ok "HTTPS aktiv – Zertifikat wird automatisch erneuert"
  else
    warn "Zertifikat konnte nicht ausgestellt werden. Zeigt die Domain auf deine öffentliche IP und ist Port 80/443 im Router an den Pi weitergeleitet?"
  fi
fi

# ---------------------------------------------------------------- Fertig
IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
step "Fertig – Protrac ${VERSION:-} läuft"
if [ -n "$DOMAIN" ]; then
  echo "  Adresse:        https://$DOMAIN"
fi
echo "  Im Heimnetz:    http://$(hostname).local   oder   http://${IP:-IP-DES-PI}"
if [ "${GENERATED:-0}" -eq 1 ]; then
  printf '  %sPasswort:       %s%s   ← jetzt notieren, es wird nicht erneut angezeigt\n' "$B" "$PASSWORD" "$N"
fi
echo "  Daten:          $DATA_DIR/tracker.sqlite"
[ "$WITH_BACKUP" -eq 1 ] && echo "  Backups:        $BACKUP_DIR"
echo "  Update:         sudo protrac-update"
if [ -z "$DOMAIN" ]; then
  echo
  warn "Ohne HTTPS funktionieren Offline-Modus, App-Installation und Mitteilungen nicht."
  echo "    Für HTTPS siehe Anleitung (Tailscale oder eigene Domain): raspberry-pi/README.md"
fi
