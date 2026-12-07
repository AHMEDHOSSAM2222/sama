#!/usr/bin/env bash
# Puts this copy of Sama HR online on an Ubuntu (22.04 / 24.04) or Debian 12 server:
# Apache + PHP + MariaDB, its own database, HTTPS from Let's Encrypt, and a backup every night.
#
#   sudo bash scripts/install-server.sh --domain=hr.example.com --company="Company name" [--email=you@example.com]
#
# Options:
#   --domain=NAME      the address people will open (its DNS must already point to this server for HTTPS)
#   --company="NAME"   company name shown in the system (first install only)
#   --email=ADDRESS    for Let's Encrypt expiry notices (optional)
#   --admin=USER       admin login to create (default: admin); the password is generated and printed once
#   --no-ssl           no HTTPS (only for a server inside the office network; phone fingerprint needs HTTPS)
#   --timezone=ZONE    server clock (default: Africa/Cairo)
#   --db-name= --db-user= --db-pass=   use a database that already exists instead of creating one
#
# Safe to run again: it keeps the database, the admin account and the settings from the first run
# (for example run it again once the domain points to the server, to add HTTPS).
#
# A second company on the same server: clone the project into another folder (e.g. /var/www/other-company)
# and run this script from there with that company's domain. Every folder gets its own database, site and backups.
set -euo pipefail

APP="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DOMAIN='' COMPANY='' EMAIL='' ADMIN='admin' SSL=1 TZ_NAME='Africa/Cairo'
DB_NAME='' DB_USER='' DB_PASS=''

for arg in "$@"; do
  case "$arg" in
    --domain=*)   DOMAIN="${arg#*=}" ;;
    --company=*)  COMPANY="${arg#*=}" ;;
    --email=*)    EMAIL="${arg#*=}" ;;
    --admin=*)    ADMIN="${arg#*=}" ;;
    --no-ssl)     SSL=0 ;;
    --timezone=*) TZ_NAME="${arg#*=}" ;;
    --db-name=*)  DB_NAME="${arg#*=}" ;;
    --db-user=*)  DB_USER="${arg#*=}" ;;
    --db-pass=*)  DB_PASS="${arg#*=}" ;;
    -h|--help)    awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; exit 0 ;;
    *) echo "Unknown option: $arg (see --help)" >&2; exit 1 ;;
  esac
done

step() { printf '\n==> %s\n' "$*"; }
fail() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || fail "Run it with sudo: sudo bash scripts/install-server.sh --domain=..."
command -v apt-get >/dev/null || fail "This script is for Ubuntu or Debian."
[ -f "$APP/public/index.php" ] || fail "Run the script from inside the project (scripts/install-server.sh)."
[ -n "$DOMAIN" ] || fail "Give the address: --domain=hr.example.com"
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || fail "--domain must be a host name like hr.example.com (no http://, no slash)."
[[ "$ADMIN" =~ ^[A-Za-z0-9._-]+$ ]] || fail "--admin may use letters, digits, dot, dash and underscore only."
if [[ "$DOMAIN" =~ ^[0-9.]+$ ]] && [ "$SSL" -eq 1 ]; then
  echo "Note: $DOMAIN is an IP address, Let's Encrypt needs a domain name. Continuing without HTTPS."
  SSL=0
fi

# One name per copy, from its folder: /var/www/sama -> site "sama", database "sama_hr", backups in /var/backups/sama
NAME="$(basename "$APP" | tr 'A-Z' 'a-z' | tr -c 'a-z0-9\n' '_' | cut -c1-24)"
[ -n "$NAME" ] || NAME='sama'
CONFIG="$APP/config/config.php"
HAS_SYSTEMD=0; [ -d /run/systemd/system ] && HAS_SYSTEMD=1

svc() { # svc start|reload NAME, with or without systemd
  if [ "$HAS_SYSTEMD" -eq 1 ]; then
    if [ "$1" = start ]; then systemctl enable --now "$2"; else systemctl reload "$2"; fi
  elif [ "$2" = apache2 ]; then
    if [ "$1" = start ]; then apache2ctl start >/dev/null 2>&1 || apache2ctl graceful; else apache2ctl graceful; fi
  else
    service "$2" start
  fi
}

step "Server clock: $TZ_NAME"
[ -f "/usr/share/zoneinfo/$TZ_NAME" ] || fail "Unknown time zone $TZ_NAME"
if [ "$HAS_SYSTEMD" -eq 1 ]; then timedatectl set-timezone "$TZ_NAME"; else ln -sf "/usr/share/zoneinfo/$TZ_NAME" /etc/localtime; echo "$TZ_NAME" > /etc/timezone; fi

step "Installing Apache, PHP and MariaDB"
export DEBIAN_FRONTEND=noninteractive
PACKAGES=(apache2 libapache2-mod-php php-cli php-mysql php-mbstring php-zip php-xml mariadb-server mariadb-client)
[ "$SSL" -eq 1 ] && PACKAGES+=(certbot)
apt-get update -q
apt-get install -y -q "${PACKAGES[@]}"
svc start mariadb
# PHP and the database use the new clock
[ "$HAS_SYSTEMD" -eq 1 ] && systemctl restart mariadb

step "Database"
if [ -f "$CONFIG" ]; then
  echo "Keeping the database settings in config/config.php"
  mapfile -t DBC < <(php -r '$c = require $argv[1]; foreach (["host", "port", "name", "user", "pass"] as $k) echo $c["db"][$k], "\n";' "$CONFIG")
  DB_HOST="${DBC[0]}" DB_PORT="${DBC[1]}" DB_NAME="${DBC[2]}" DB_USER="${DBC[3]}" DB_PASS="${DBC[4]}"
  # A config copied from XAMPP uses root with no password, which the web server cannot use on Linux
  [ "$DB_USER" != root ] || fail "config/config.php uses the database user root. Delete config/config.php and run again: the script then makes a database user of its own."
else
  DB_HOST='localhost' DB_PORT='3306'
  if [ -n "$DB_NAME" ]; then
    [ -n "$DB_USER" ] || fail "--db-name needs --db-user and --db-pass too."
    echo "Using the existing database $DB_NAME"
  else
    DB_NAME="${NAME}_hr" DB_USER="${NAME}_hr"
    DB_PASS="$(php -r 'echo bin2hex(random_bytes(16));')"
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
    echo "Created database $DB_NAME and its own user"
  fi
  php -r '
    [$file, $host, $name, $user, $pass] = array_slice($argv, 1);
    $c = file_get_contents(dirname($file) . "/config.example.php");
    $c = preg_replace("/getenv\(.DB_HOST.\) \?: .127\.0\.0\.1./", var_export($host, true), $c);
    $c = preg_replace("/getenv\(.DB_NAME.\) \?: .sama_hr./", var_export($name, true), $c);
    $c = preg_replace("/getenv\(.DB_USER.\) \?: .root./", var_export($user, true), $c);
    $c = preg_replace("/getenv\(.DB_PASS.\) !== false \? getenv\(.DB_PASS.\) : ../", var_export($pass, true), $c);
    file_put_contents($file, $c);
  ' "$CONFIG" "$DB_HOST" "$DB_NAME" "$DB_USER" "$DB_PASS"
  grep -q "$DB_NAME" "$CONFIG" || fail "Could not write config/config.php"
fi
chown root:www-data "$CONFIG"
chmod 640 "$CONFIG"

step "Tables and admin account"
INSTALL_ARGS=(--admin="$ADMIN")
[ -n "$COMPANY" ] && INSTALL_ARGS+=(--company="$COMPANY")
INSTALL_OUT="$(php "$APP/database/install.php" "${INSTALL_ARGS[@]}")"
echo "$INSTALL_OUT"

step "Files"
mkdir -p "$APP/storage/documents" "$APP/storage/leave-attachments"
chown -R www-data:www-data "$APP/storage"
chmod -R u+rwX,g+rX,o-rwx "$APP/storage"

step "Web site: $DOMAIN"
SITE="/etc/apache2/sites-available/$NAME.conf"
SSL_SITE="/etc/apache2/sites-available/$NAME-ssl.conf"
CERT="/etc/letsencrypt/live/$DOMAIN"

site_body() { # the part both the http and the https site share
  cat <<CONF
    ServerName $DOMAIN
    DocumentRoot $APP/public
    <Directory $APP/public>
        AllowOverride All
        Require all granted
    </Directory>
    <IfModule php_module>
        php_value upload_max_filesize 12M
        php_value post_max_size 16M
        php_value memory_limit 256M
    </IfModule>
    ErrorLog \${APACHE_LOG_DIR}/$NAME-error.log
    CustomLog \${APACHE_LOG_DIR}/$NAME-access.log combined
CONF
}

write_http_site() { # $1 = 1 to send people to https:// (fingerprint terminals keep using plain http)
  {
    echo "# Sama HR in $APP (written by scripts/install-server.sh)"
    echo "<VirtualHost *:80>"
    site_body
    if [ "$1" -eq 1 ]; then
      cat <<CONF
    # Browsers go to https://. Fingerprint terminals talk plain HTTP to /iclock/, so that path is not redirected.
    # THE_REQUEST (the request line as sent) and not REQUEST_URI, which turns into /index.php after the rewrite in public/.htaccess
    RewriteEngine On
    RewriteCond %{THE_REQUEST} !^\S+\s+(https?://[^/]+)?/iclock
    RewriteCond %{THE_REQUEST} !^\S+\s+/\.well-known/acme-challenge/
    RewriteRule ^ https://$DOMAIN%{REQUEST_URI} [R=301,L]
CONF
    fi
    echo "</VirtualHost>"
  } > "$SITE"
}

a2enmod -q rewrite >/dev/null
if [ ! -f /etc/apache2/conf-available/servername.conf ]; then # silences "Could not reliably determine the server's name"
  echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf
  a2enconf -q servername >/dev/null
fi
[ -f "$CERT/fullchain.pem" ] && HAVE_CERT=1 || HAVE_CERT=0
if [ "$SSL" -eq 1 ] && [ "$HAVE_CERT" -eq 1 ]; then write_http_site 1; else write_http_site 0; fi
a2ensite -q "$NAME" >/dev/null
# The first copy on this server also answers when a terminal is set to the server's IP instead of the domain
if [ -e /etc/apache2/sites-enabled/000-default.conf ]; then a2dissite -q 000-default >/dev/null; fi
apache2ctl configtest
svc start apache2
svc reload apache2

if [ "$SSL" -eq 1 ] && [ "$HAVE_CERT" -eq 0 ]; then
  step "HTTPS certificate from Let's Encrypt"
  CERTBOT_MAIL=(--register-unsafely-without-email)
  [ -n "$EMAIL" ] && CERTBOT_MAIL=(-m "$EMAIL")
  RELOAD='apache2ctl graceful'
  if certbot certonly --webroot -w "$APP/public" -d "$DOMAIN" --non-interactive --agree-tos "${CERTBOT_MAIL[@]}" \
       --deploy-hook "$RELOAD"; then
    HAVE_CERT=1
  else
    echo
    echo "Could not get a certificate. Check that $DOMAIN points to this server's IP address and that ports 80 and 443 are open,"
    echo "then run this script again. Until then the site works on http://$DOMAIN"
  fi
fi

if [ "$SSL" -eq 1 ] && [ "$HAVE_CERT" -eq 1 ]; then
  a2enmod -q ssl >/dev/null
  {
    echo "# Sama HR in $APP over HTTPS (written by scripts/install-server.sh)"
    echo "<VirtualHost *:443>"
    site_body
    echo "    SSLEngine on"
    echo "    SSLCertificateFile $CERT/fullchain.pem"
    echo "    SSLCertificateKeyFile $CERT/privkey.pem"
    echo "</VirtualHost>"
  } > "$SSL_SITE"
  a2ensite -q "$NAME-ssl" >/dev/null
  write_http_site 1
  apache2ctl configtest
  svc reload apache2
  URL="https://$DOMAIN"
else
  URL="http://$DOMAIN"
fi
# Links and phone fingerprints use the exact public address
sed -i "s#^\([[:space:]]*'app_url'[[:space:]]*=>[[:space:]]*\).*#\1'$URL',#" "$CONFIG"

if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q 'Status: active'; then
  step "Firewall: opening ports 80 and 443"
  ufw allow 'Apache Full'
fi

step "Nightly backup"
BACKUPS="/var/backups/$NAME"
DB_CNF="/etc/$NAME-backup.cnf"
mkdir -p "$BACKUPS"
chmod 700 "$BACKUPS"
umask 077
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\n' "$DB_HOST" "$DB_PORT" "$DB_USER" "$DB_PASS" > "$DB_CNF"
umask 022
cat > "/etc/cron.d/$NAME-backup" <<CRON
# Sama HR in $APP: database + uploaded files every night at 02:30, kept 14 days (written by scripts/install-server.sh)
30 2 * * * root umask 077; d=\$(date +\\%F); mysqldump --defaults-extra-file=$DB_CNF --single-transaction --no-tablespaces $DB_NAME | gzip > $BACKUPS/db-\$d.sql.gz; tar czf $BACKUPS/files-\$d.tar.gz -C $APP storage; find $BACKUPS -type f -mtime +14 -delete
CRON
chmod 644 "/etc/cron.d/$NAME-backup"

step "Fingerprint terminals added by IP address: download punches every 5 minutes"
cat > "/etc/cron.d/$NAME-terminals" <<CRON
# Sama HR in $APP: read the terminals added by IP address (port 4370) every 5 minutes (written by scripts/install-server.sh)
*/5 * * * * www-data php $APP/scripts/pull-devices.php >> /tmp/$NAME-terminals.log 2>&1
CRON
chmod 644 "/etc/cron.d/$NAME-terminals"
step "Emails: send waiting emails every 5 minutes (and the morning attendance emails)"
cat > "/etc/cron.d/$NAME-emails" <<CRON
# Sama HR in $APP: send queued emails, retry failures, attendance emails from 08:00 (written by scripts/install-server.sh)
*/5 * * * * www-data php $APP/scripts/send-emails.php >> /tmp/$NAME-emails.log 2>&1
CRON
chmod 644 "/etc/cron.d/$NAME-emails"
# Take the first backup now, which also proves the backup works
(umask 077; mysqldump --defaults-extra-file="$DB_CNF" --single-transaction --no-tablespaces "$DB_NAME" | gzip > "$BACKUPS/db-$(date +%F).sql.gz")
(umask 077; tar czf "$BACKUPS/files-$(date +%F).tar.gz" -C "$APP" storage)

PASSWORD_LINE="$(printf '%s\n' "$INSTALL_OUT" | grep '^Admin account created' || true)"
cat <<DONE

==============================================================
 Sama HR is online:  $URL
DONE
if [ -n "$PASSWORD_LINE" ]; then
  echo " Admin login: ${PASSWORD_LINE#Admin account created: }"
  echo " Write the password down now, it is shown only once."
else
  echo " Admin account: unchanged (already created on the first run)"
fi
cat <<DONE

 Fingerprint terminals: Menu > Comm. > Cloud Server Setting
   Server address: $DOMAIN    Port: 80
   Enable domain name: ON     HTTPS: OFF     Proxy: OFF
 Then approve each terminal on the Fingerprint terminals page.

 Backups: every night at 02:30 in $BACKUPS (14 days kept).
 Copy them to another place now and then.

 Update later:  cd $APP && sudo git pull
==============================================================
DONE
