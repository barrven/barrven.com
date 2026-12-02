#!/usr/bin/env bash
#
# Provision an Ubuntu 24.04 LTS VPS to serve barrven.com with Apache + PHP + SQLite.
#
# Usage (as root, after copying the project to the server):
#   sudo bash /var/www/barrven.com/deploy/install.sh
#
# Optional environment variables:
#   PROJECT_DIR     Where the project lives        (default: the parent of this script's folder)
#   DOMAIN          Site hostname                  (default: barrven.com)
#   CF_CERT / CF_KEY  Paths to a Cloudflare Origin CA certificate and key
#                   (default: /etc/ssl/cloudflare/origin.pem and origin.key).
#                   If both files exist, an HTTPS vhost on :443 is created.
#                   Otherwise only HTTP :80 is set up (fine for Cloudflare
#                   "Flexible" SSL mode).
#
# Safe to re-run: every step is idempotent. An existing .env is never overwritten.

set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run as root (sudo bash $0)" >&2
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="${PROJECT_DIR:-$(dirname "$SCRIPT_DIR")}"
PROJECT_DIR="${PROJECT_DIR%/}"
DOMAIN="${DOMAIN:-barrven.com}"
CF_CERT="${CF_CERT:-/etc/ssl/cloudflare/origin.pem}"
CF_KEY="${CF_KEY:-/etc/ssl/cloudflare/origin.key}"
SITE_NAME="barrven"
WEB_USER="www-data"

if [[ ! -f "$PROJECT_DIR/public/index.php" ]]; then
    echo "No public/index.php under $PROJECT_DIR. Place the project in /var/www/ first" >&2
    echo "(or set PROJECT_DIR=/path/to/project)." >&2
    exit 1
fi

log() { printf '\n==> %s\n' "$*"; }

# --- Packages ----------------------------------------------------------------
log "Installing Apache, PHP and SQLite (skips what is already installed)"
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
# php-common ships fileinfo; php-sqlite3 provides pdo_sqlite; mbstring for safety.
apt-get install -y \
    apache2 \
    php libapache2-mod-php php-cli php-sqlite3 php-mbstring php-xml php-curl \
    sqlite3 \
    ca-certificates

# --- Apache modules ----------------------------------------------------------
log "Enabling Apache modules"
a2enmod rewrite headers ssl >/dev/null
# mod_php needs the prefork MPM; Ubuntu's php package already arranges this,
# but make sure event/worker is not left enabled.
if [[ -e /etc/apache2/mods-enabled/mpm_event.load ]]; then
    a2dismod mpm_event >/dev/null || true
    a2enmod mpm_prefork >/dev/null
fi
a2enmod "php$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')" >/dev/null 2>&1 || true

# --- Virtual host ------------------------------------------------------------
log "Writing virtual host for $DOMAIN -> $PROJECT_DIR/public"
vhost_body() {
    cat <<EOF
	ServerName ${DOMAIN}
	ServerAlias www.${DOMAIN}
	ServerAdmin webmaster@localhost
	DocumentRoot ${PROJECT_DIR}/public

	# Only public/ is served. Real files under it (assets) are served directly;
	# every other request goes to the front controller.
	<Directory ${PROJECT_DIR}/public>
		Options -Indexes -FollowSymLinks
		AllowOverride None
		Require all granted
	</Directory>
	RewriteEngine On
	RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f
	RewriteRule ^ /index.php [END]

	ErrorLog \${APACHE_LOG_DIR}/${SITE_NAME}-error.log
	CustomLog \${APACHE_LOG_DIR}/${SITE_NAME}-access.log combined
EOF
}

HTTPS_ENABLED=0
{
    echo "<VirtualHost *:80>"
    vhost_body
    echo "</VirtualHost>"
    if [[ -f "$CF_CERT" && -f "$CF_KEY" ]]; then
        HTTPS_ENABLED=1
        echo
        echo "<VirtualHost *:443>"
        vhost_body
        echo "	SSLEngine on"
        echo "	SSLCertificateFile ${CF_CERT}"
        echo "	SSLCertificateKeyFile ${CF_KEY}"
        echo "</VirtualHost>"
    fi
} > "/etc/apache2/sites-available/${SITE_NAME}.conf"

if [[ $HTTPS_ENABLED -eq 1 ]]; then
    chmod 600 "$CF_KEY"
else
    echo "No Cloudflare origin cert at $CF_CERT / $CF_KEY: HTTP :80 only."
    echo "Put them there and re-run to enable HTTPS on :443."
fi

a2dissite 000-default >/dev/null 2>&1 || true
a2ensite "${SITE_NAME}" >/dev/null

# Hide Apache/PHP version details.
cat > /etc/apache2/conf-available/barrven-hardening.conf <<'EOF'
ServerTokens Prod
ServerSignature Off
EOF
a2enconf barrven-hardening >/dev/null

# --- PHP settings ------------------------------------------------------------
log "Applying PHP settings"
PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
cat > "/etc/php/${PHP_VER}/apache2/conf.d/99-barrven.ini" <<'EOF'
expose_php = Off
display_errors = Off
log_errors = On
upload_max_filesize = 32M
post_max_size = 40M
session.cookie_httponly = 1
session.use_strict_mode = 1
EOF

# --- Project files, .env, permissions ---------------------------------------
log "Preparing storage, .env and permissions"
mkdir -p "$PROJECT_DIR"/storage/{db,uploads,logs,backups}
touch "$PROJECT_DIR/storage/.gitkeep"

if [[ ! -f "$PROJECT_DIR/.env" ]]; then
    cat > "$PROJECT_DIR/.env" <<EOF
APP_ENV=production
APP_DEBUG=false
APP_URL=https://${DOMAIN}
EOF
    echo "Created $PROJECT_DIR/.env (edit it if needed)."
else
    echo "Keeping existing $PROJECT_DIR/.env"
fi

# Code is owned by root and read-only to Apache; only storage/ is writable.
chown -R root:root "$PROJECT_DIR"
chmod -R u=rwX,go=rX "$PROJECT_DIR"
chown -R "$WEB_USER:$WEB_USER" "$PROJECT_DIR/storage"
chmod -R u=rwX,g=rX,o= "$PROJECT_DIR/storage"
# .env may contain secrets: readable by root and Apache only.
chown root:"$WEB_USER" "$PROJECT_DIR/.env"
chmod 640 "$PROJECT_DIR/.env"

# --- Validate and start ------------------------------------------------------
log "Checking configuration and (re)starting Apache"
apache2ctl configtest
systemctl enable apache2 >/dev/null
systemctl restart apache2

# --- Firewall (only if ufw is active) ---------------------------------------
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    log "Opening HTTP/HTTPS in ufw"
    ufw allow 'Apache Full' >/dev/null || { ufw allow 80/tcp; ufw allow 443/tcp; }
fi

# --- Smoke test --------------------------------------------------------------
log "Smoke test"
CODE="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: ${DOMAIN}" http://127.0.0.1/ || true)"
echo "GET / -> HTTP ${CODE}"
php -m | grep -Ei '^(pdo_sqlite|sqlite3|fileinfo)$' | sed 's/^/PHP module: /'

cat <<EOF

Done.
  Project:   ${PROJECT_DIR}
  Web root:  ${PROJECT_DIR}/public
  Site:      http://${DOMAIN}/
EOF
if [[ $HTTPS_ENABLED -eq 1 ]]; then
    echo "  HTTPS:     :443 enabled with the Cloudflare origin cert (set Cloudflare SSL mode to Full (strict))."
else
    echo "  HTTPS:     no origin cert installed (use Cloudflare SSL mode Flexible, or add the cert and re-run)."
fi
