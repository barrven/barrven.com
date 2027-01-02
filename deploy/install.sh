#!/usr/bin/env bash
#
# Install everything needed to run barrven.com (PHP 8.2+, SQLite, and on a
# server Apache) and prepare the project. Cross-platform, two modes:
#
#   server  (--prod) Debian/Ubuntu or RHEL/Fedora/Rocky/Alma as root, or native
#           Windows (Git Bash, elevated, with Chocolatey): installs Apache + PHP +
#           SQLite, serves ONLY <project>/public, applies permissions, PHP limits
#           and (optionally) a Cloudflare origin cert for HTTPS. On Windows it
#           installs Apache and PHP (thread-safe, mod_php) under C:/Apache24 and
#           C:/php and registers the Apache2.4 service.
#   dev     macOS, Windows (Git Bash / MSYS / WSL), Arch and other setups, or
#           anything without root: installs PHP + SQLite with the platform's
#           package manager (Homebrew, winget/Chocolatey/Scoop, apt, dnf,
#           pacman), creates storage/ and .env. Then run ./serve.sh.
#
# Usage:
#   sudo bash deploy/install.sh --prod   # production Linux server
#   bash deploy/install.sh --prod        # production Windows (Administrator Git Bash)
#   bash deploy/install.sh --dev         # macOS / Windows / local dev
# With neither flag it asks (and refuses to guess when there is no terminal).
#
# Optional environment variables:
#   MODE            server | dev   (same as --prod / --dev)
#   PROJECT_DIR     Where the project lives        (default: the parent of this script's folder)
#   DOMAIN          Site hostname (server mode)    (default: barrven.com)
#   APACHE_ROOT / PHP_DIR  Windows only: install dirs (default C:/Apache24, C:/php)
#   CF_CERT / CF_KEY  Cloudflare Origin CA certificate and key paths (server mode,
#                   default /etc/ssl/cloudflare/origin.{pem,key}; on Windows
#                   %ProgramData%/cloudflare/origin.{pem,key}). If both
#                   exist an HTTPS vhost on :443 is created; otherwise only HTTP :80
#                   (fine for Cloudflare "Flexible" SSL mode).
#
# Safe to re-run: every step is idempotent. An existing .env is never overwritten.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="${PROJECT_DIR:-$(dirname "$SCRIPT_DIR")}"
PROJECT_DIR="${PROJECT_DIR%/}"
DOMAIN="${DOMAIN:-barrven.com}"
SITE_NAME="barrven"

log() { printf '\n==> %s\n' "$*"; }
die() { echo "ERROR: $*" >&2; exit 1; }
have() { command -v "$1" >/dev/null 2>&1; }

[[ -f "$PROJECT_DIR/public/index.php" ]] || die "No public/index.php under $PROJECT_DIR. Put the project there first (or set PROJECT_DIR=/path/to/project)."

# --- Detect platform and mode ------------------------------------------------
UNAME="$(uname -s)"
OS=other; FAMILY=""
case "$UNAME" in
    Darwin) OS=macos ;;
    MINGW*|MSYS*|CYGWIN*) OS=windows ;;
    Linux)
        OS=linux
        if have apt-get; then FAMILY=debian
        elif have dnf || have yum; then FAMILY=rhel
        elif have pacman; then FAMILY=arch
        fi ;;
esac

# Mode is explicit: --prod / --dev (or MODE=server|dev). If neither is given,
# ask on the terminal; with no terminal, refuse rather than guess.
if [[ $OS == windows ]]; then
    CF_DIR="$(cygpath -u "${PROGRAMDATA:-C:/ProgramData}")/cloudflare"
else
    CF_DIR=/etc/ssl/cloudflare
fi
CF_CERT="${CF_CERT:-$CF_DIR/origin.pem}"
CF_KEY="${CF_KEY:-$CF_DIR/origin.key}"

MODE="${MODE:-}"
for arg in "$@"; do
    case "$arg" in
        --prod|--production|--server) MODE=server ;;
        --dev|--development|--local)  MODE=dev ;;
        -h|--help) sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | sed '$d;s/^# \{0,1\}//'; exit 0 ;;
        *) die "Unknown option '$arg' (use --prod or --dev)." ;;
    esac
done
[[ $MODE == prod || $MODE == production ]] && MODE=server
if [[ -z $MODE ]]; then
    if [[ -r /dev/tty ]] && { : </dev/tty; } 2>/dev/null; then
        suggest=dev
        [[ $OS == linux && ( $FAMILY == debian || $FAMILY == rhel ) && $EUID -eq 0 ]] && suggest=prod
        [[ $OS == windows ]] && suggest=dev
        read -r -p "Install for production (Apache, root) or development (local PHP)? [prod/dev] (default: $suggest) " reply </dev/tty || reply=""
        case "${reply:-$suggest}" in
            p*|P*) MODE=server ;;
            d*|D*) MODE=dev ;;
            *) die "Please answer 'prod' or 'dev'." ;;
        esac
    else
        die "Specify the mode: --prod or --dev."
    fi
fi
is_windows_admin() { id -G | tr ' ' '\n' | grep -qx 544; }
if [[ $MODE == server ]]; then
    if [[ $OS == windows ]]; then
        is_windows_admin || die "Windows production install needs an elevated shell: run Git Bash as Administrator."
        have choco || die "Chocolatey is required for the Windows production install: https://chocolatey.org/install  (then re-run)."
    else
        [[ $OS == linux && ( $FAMILY == debian || $FAMILY == rhel ) ]] || die "Production mode supports Debian/Ubuntu, RHEL-family Linux and Windows. Use --dev."
        [[ $EUID -eq 0 ]] || die "Production mode must run as root (sudo bash $0 --prod)."
    fi
elif [[ $MODE != dev ]]; then
    die "MODE must be 'server' or 'dev'."
fi
echo "Platform: $OS${FAMILY:+/$FAMILY}, mode: $MODE"

# --- Dev mode: PHP + SQLite for local use ------------------------------------
php_ok() { have php && php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' >/dev/null 2>&1; }

# Run a command as root (directly, or via sudo).
as_root() { if [[ $EUID -eq 0 ]]; then "$@"; elif have sudo; then sudo "$@"; else die "Need root or sudo to run: $*"; fi; }

# On Windows/Arch the PHP extensions are off until enabled in php.ini.
enable_php_exts() {
    have php || return 0
    local ini dir ext
    ini="$(php -r 'echo php_ini_loaded_file();' 2>/dev/null || true)"
    if [[ -z $ini ]]; then
        dir="$(dirname "$(command -v php)")"
        if [[ -f $dir/php.ini-development ]]; then
            cp "$dir/php.ini-development" "$dir/php.ini" 2>/dev/null || as_root cp "$dir/php.ini-development" "$dir/php.ini"
            ini="$dir/php.ini"
            echo "Created $ini"
        fi
    fi
    [[ -n $ini && -f $ini ]] || return 0
    for ext in pdo_sqlite sqlite3 fileinfo mbstring; do
        php -m 2>/dev/null | tr -d '\r' | grep -qix "$ext" && continue
        if grep -Eq "^[;[:space:]]*extension[[:space:]]*=[[:space:]]*(php_)?$ext(\.dll)?[[:space:]]*$" "$ini"; then
            if [[ -w $ini ]]; then SUDO=""; else SUDO=as_root; fi
            $SUDO sed -i -E "s/^[;[:space:]]*(extension[[:space:]]*=[[:space:]]*(php_)?$ext(\.dll)?)[[:space:]]*$/\1/" "$ini"
        fi
    done
}

install_dev() {
    log "Installing PHP and SQLite"
    if php_ok; then
        echo "PHP $(php -r 'echo PHP_VERSION;') already installed."
    else
        case "$OS" in
            macos)
                have brew || die "Homebrew is required: https://brew.sh  (then re-run)."
                brew install php sqlite ;;
            windows)
                if   have winget;     then winget install --id PHP.PHP.8.3 -e --accept-source-agreements --accept-package-agreements || true
                elif have winget.exe; then winget.exe install --id PHP.PHP.8.3 -e --accept-source-agreements --accept-package-agreements || true
                elif have choco;      then choco install php sqlite -y
                elif have scoop;      then scoop install php sqlite
                else die "Install PHP 8.2+ manually (winget/Chocolatey/Scoop not found): https://windows.php.net/download"; fi
                echo "If PHP is not found below, open a new terminal so PATH refreshes, then re-run." ;;
            linux)
                case "$FAMILY" in
                    debian) as_root apt-get update -y
                            as_root env DEBIAN_FRONTEND=noninteractive apt-get install -y php-cli php-sqlite3 php-mbstring php-xml sqlite3 ;;
                    rhel)   as_root "$(have dnf && echo dnf || echo yum)" install -y php-cli php-pdo php-mbstring php-xml sqlite ;;
                    arch)   as_root pacman -S --needed --noconfirm php php-sqlite sqlite ;;
                    *)      die "No supported package manager (apt/dnf/yum/pacman). Install PHP 8.2+ with pdo_sqlite, fileinfo, mbstring yourself." ;;
                esac ;;
            *) die "Unsupported OS '$UNAME'. Install PHP 8.2+ with pdo_sqlite, fileinfo, mbstring yourself." ;;
        esac
    fi
    hash -r 2>/dev/null || true
    enable_php_exts
    php_ok || die "PHP 8.2+ not found on PATH after install (open a new terminal and re-run, or install it manually)."

    log "Preparing storage and .env"
    mkdir -p "$PROJECT_DIR"/storage/{db,uploads,logs,sessions,backups}
    if [[ ! -f $PROJECT_DIR/.env ]]; then
        printf 'APP_ENV=development\nAPP_DEBUG=true\nAPP_URL=http://localhost:8000\n' > "$PROJECT_DIR/.env"
        echo "Created $PROJECT_DIR/.env"
    else
        echo "Keeping existing $PROJECT_DIR/.env"
    fi

    log "Checking PHP modules"
    local m missing=0
    for m in pdo_sqlite fileinfo mbstring; do
        if php -m | tr -d '\r' | grep -qix "$m"; then echo "PHP module: $m"
        else echo "MISSING PHP module: $m (enable it in $(php -r 'echo php_ini_loaded_file() ?: "php.ini";'))" >&2; missing=1; fi
    done
    cat <<EOT

Done. Start the site with:
  cd "$PROJECT_DIR" && ./serve.sh        # http://localhost:8000/
EOT
    [[ $missing -eq 0 ]] || exit 1
}

if [[ $MODE == dev ]]; then
    install_dev
    exit 0
fi

# ===========================================================================
# Server mode (Debian/Ubuntu or RHEL family, root)
# ===========================================================================
WEB_USER=www-data
DOC_DIR="$PROJECT_DIR"           # path as Apache sees it
CF_CERT_CONF="$CF_CERT"; CF_KEY_CONF="$CF_KEY"
if [[ $OS == windows ]]; then
    APACHE_ROOT="${APACHE_ROOT:-C:/Apache24}"; APACHE_ROOT="${APACHE_ROOT//\\//}"
    PHP_DIR="${PHP_DIR:-C:/php}"; PHP_DIR="${PHP_DIR//\\//}"
    APACHE_SVC=Apache2.4
    VHOST_FILE="$APACHE_ROOT/conf/extra/${SITE_NAME}.conf"
    LOG_PREFIX=logs
    DOC_DIR="$(cygpath -m "$PROJECT_DIR")"
    CF_CERT_CONF="$(cygpath -m "$CF_CERT")"; CF_KEY_CONF="$(cygpath -m "$CF_KEY")"
elif [[ $FAMILY == debian ]]; then
    APACHE_SVC=apache2
    VHOST_FILE="/etc/apache2/sites-available/${SITE_NAME}.conf"
    LOG_PREFIX='${APACHE_LOG_DIR}'
else
    APACHE_SVC=httpd
    WEB_USER=apache
    VHOST_FILE="/etc/httpd/conf.d/${SITE_NAME}.conf"
    LOG_PREFIX=logs
    PKG="$(have dnf && echo dnf || echo yum)"
fi

# --- Packages ----------------------------------------------------------------
log "Installing Apache, PHP and SQLite (skips what is already installed)"
# Windows: Apache (Apache Lounge build) + thread-safe PHP for mod_php, via Chocolatey.
win_install() {
    [[ -x $APACHE_ROOT/bin/httpd.exe ]] || MSYS2_ARG_CONV_EXCL='*' choco install apache-httpd -y --params "'/installLocation:$(cygpath -w "$APACHE_ROOT") /port:80 /noService'"
    [[ -f $PHP_DIR/php8apache2_4.dll ]] || MSYS2_ARG_CONV_EXCL='*' choco install php -y --force --params "'/ThreadSafe /InstallDir:$(cygpath -w "$PHP_DIR") /DontAddToPath'"
    choco install sqlite -y
    [[ -x $APACHE_ROOT/bin/httpd.exe ]] || die "Apache not found at $APACHE_ROOT (set APACHE_ROOT to where it was installed)."
    [[ -f $PHP_DIR/php8apache2_4.dll ]] || die "Thread-safe PHP (php8apache2_4.dll) not found in $PHP_DIR (set PHP_DIR, or install the thread-safe PHP zip there)."
    php() { "$PHP_DIR/php.exe" "$@"; }

    log "Configuring Apache modules and PHP ini"
    local conf="$APACHE_ROOT/conf/httpd.conf" ini="$PHP_DIR/php.ini" ext
    [[ -f $conf ]] || die "$conf not found."
    sed -i -E 's/^#[[:space:]]*(LoadModule (rewrite|headers|ssl|socache_shmcb)_module )/\1/' "$conf"
    sed -i -E "s|^Define SRVROOT .*|Define SRVROOT \"$APACHE_ROOT\"|" "$conf"
    for f in "${SITE_NAME}.conf" "${SITE_NAME}-hardening.conf"; do
        grep -q "^Include conf/extra/$f" "$conf" || printf '\nInclude conf/extra/%s\n' "$f" >> "$conf"
    done
    if [[ ! -f $ini ]]; then
        [[ -f $PHP_DIR/php.ini-production ]] || die "No php.ini-production in $PHP_DIR."
        cp "$PHP_DIR/php.ini-production" "$ini"
    fi
    sed -i -E "s|^;?[[:space:]]*extension_dir[[:space:]]*=[[:space:]]*\"ext\"|extension_dir = \"$PHP_DIR/ext\"|" "$ini"
    for ext in pdo_sqlite sqlite3 fileinfo mbstring openssl curl; do
        sed -i -E "s/^;[[:space:]]*(extension[[:space:]]*=[[:space:]]*$ext)[[:space:]]*\$/\1/" "$ini"
    done
}

if [[ $OS == windows ]]; then
    win_install
elif [[ $FAMILY == debian ]]; then
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -y
    # php-common ships fileinfo; php-sqlite3 provides pdo_sqlite; mbstring for safety.
    apt-get install -y \
        apache2 \
        php libapache2-mod-php php-cli php-sqlite3 php-mbstring php-xml php-curl php-gd \
        sqlite3 ffmpeg \
        ca-certificates openssl curl

    log "Enabling Apache modules"
    a2enmod rewrite headers ssl >/dev/null
    # mod_php needs the prefork MPM; make sure event/worker is not left enabled.
    if [[ -e /etc/apache2/mods-enabled/mpm_event.load ]]; then
        a2dismod mpm_event >/dev/null || true
        a2enmod mpm_prefork >/dev/null
    fi
    a2enmod "php$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')" >/dev/null 2>&1 || true
else
    # mod_ssl, mod_rewrite and mod_headers come with httpd/mod_ssl; PHP runs via php-fpm.
    "$PKG" install -y httpd mod_ssl php php-cli php-fpm php-pdo php-mbstring php-xml php-gd php-json sqlite ca-certificates openssl curl policycoreutils-python-utils \
        || "$PKG" install -y httpd mod_ssl php php-cli php-fpm php-pdo php-mbstring php-xml php-gd sqlite ca-certificates openssl curl
fi
php_ok || die "PHP 8.2+ is required but $(php -r 'echo PHP_VERSION;' 2>/dev/null || echo 'none') was installed. Use a newer distro release or add a PHP repository (e.g. Remi / Ondrej PPA)."

# --- Cloudflare origin certificate -------------------------------------------
# Prompts on the terminal (/dev/tty), so it also works when the script is piped.
# Paste the PEM block, ending with its -----END ...----- line. Empty first line skips.
read_pem() {  # read_pem <silent:0|1> <outfile>
    local silent="$1" out="$2" line first=1 flags=(-r)
    [[ $silent == 1 ]] && flags+=(-s)
    : > "$out"
    while IFS= read "${flags[@]}" line; do
        line="${line%$'\r'}"
        if [[ $first -eq 1 && -z "$line" ]]; then return 1; fi
        first=0
        printf '%s\n' "$line" >> "$out"
        [[ "$line" == -----END* ]] && break
    done </dev/tty
    [[ $silent == 1 ]] && echo >&2
    [[ -s "$out" ]]
}

ask_pem() {  # ask_pem <label> <path> <silent> <openssl-check...>
    local label="$1" path="$2" silent="$3"; shift 3
    local tmp reply
    if [[ -f "$path" ]]; then
        read -r -p "$label already exists at $path. Update it? [y/N] " reply </dev/tty || return 0
        [[ "$reply" =~ ^[Yy]$ ]] || return 0
    else
        echo "$label not found at $path."
    fi
    tmp="$(mktemp)"
    while true; do
        echo "Paste the $label (PEM, including BEGIN/END lines). Press Enter on an empty line to skip:"
        if ! read_pem "$silent" "$tmp"; then
            echo "Skipped $label."
            rm -f "$tmp"; return 0
        fi
        if "$@" < "$tmp" >/dev/null 2>&1; then
            install -D -m "$([[ $silent == 1 ]] && echo 600 || echo 644)" "$tmp" "$path"
            rm -f "$tmp"
            echo "Saved $path"
            return 0
        fi
        echo "That doesn't look like a valid $label. Try again." >&2
    done
}

if [[ -r /dev/tty ]] && { : </dev/tty; } 2>/dev/null; then
    log "Cloudflare origin certificate"
    ask_pem "Cloudflare origin certificate (public)" "$CF_CERT" 0 openssl x509 -noout
    ask_pem "Cloudflare origin private key" "$CF_KEY" 1 openssl pkey -noout
    if [[ -f "$CF_CERT" && -f "$CF_KEY" ]]; then
        cert_pub="$(openssl x509 -in "$CF_CERT" -noout -pubkey 2>/dev/null || true)"
        key_pub="$(openssl pkey -in "$CF_KEY" -pubout 2>/dev/null || true)"
        if [[ -z "$cert_pub" || "$cert_pub" != "$key_pub" ]]; then
            echo "ERROR: the certificate and private key do not match. Fix them and re-run." >&2
            exit 1
        fi
    fi
else
    echo "No terminal available: keeping existing Cloudflare cert/key (if any)."
fi

# --- Virtual host ------------------------------------------------------------
log "Writing virtual host for $DOMAIN -> $PROJECT_DIR/public"
[[ $OS == windows ]] && mkdir -p "$APACHE_ROOT/conf/extra"
vhost_body() {
    cat <<EOF
	ServerName ${DOMAIN}
	ServerAlias www.${DOMAIN}
	ServerAdmin webmaster@localhost
	DocumentRoot ${DOC_DIR}/public

	# Only public/ is served. Real files under it (assets) are served directly;
	# every other request goes to the front controller.
	<Directory ${DOC_DIR}/public>
		Options -Indexes -FollowSymLinks
		AllowOverride None
		Require all granted
	</Directory>
	RewriteEngine On
	# One host: www.${DOMAIN} is a permanent redirect to ${DOMAIN} (the query string is kept).
	# http to https is Cloudflare's job ("Always Use HTTPS"); redirecting here too
	# would loop if its SSL mode were ever set to Flexible.
	RewriteCond %{HTTP_HOST} =www.${DOMAIN} [NC]
	RewriteRule ^ https://${DOMAIN}%{REQUEST_URI} [R=301,L]
	RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f
	RewriteRule ^ /index.php [END]

	# asset() in src/helpers.php links files as ?v=<mtime>, so a changed file gets a
	# new URL and a versioned one can be cached for a year. Unversioned URLs are left alone.
	<IfModule mod_headers.c>
		<LocationMatch "^/assets/">
			Header set Cache-Control "public, max-age=31536000, immutable" "expr=%{QUERY_STRING} =~ /^v=[0-9]+$/"
		</LocationMatch>
	</IfModule>

	ErrorLog ${LOG_PREFIX}/${SITE_NAME}-error.log
	CustomLog ${LOG_PREFIX}/${SITE_NAME}-access.log combined
EOF
}

HTTPS_ENABLED=0
{
    if [[ $OS == windows ]]; then
        # mod_php (thread-safe PHP) for the whole server.
        echo "LoadModule php_module \"${PHP_DIR}/php8apache2_4.dll\""
        echo "PHPIniDir \"${PHP_DIR}\""
        echo "AddHandler application/x-httpd-php .php"
        echo "DirectoryIndex index.php"
        [[ -f "$CF_CERT" && -f "$CF_KEY" ]] && echo "Listen 443"
        echo
    fi
    echo "<VirtualHost *:80>"
    vhost_body
    echo "</VirtualHost>"
    if [[ -f "$CF_CERT" && -f "$CF_KEY" ]]; then
        HTTPS_ENABLED=1
        echo
        echo "<VirtualHost *:443>"
        vhost_body
        echo "	SSLEngine on"
        echo "	SSLCertificateFile ${CF_CERT_CONF}"
        echo "	SSLCertificateKeyFile ${CF_KEY_CONF}"
        echo "</VirtualHost>"
    fi
} > "$VHOST_FILE"

if [[ $HTTPS_ENABLED -eq 1 ]]; then
    chmod 600 "$CF_KEY"
else
    echo "No Cloudflare origin cert at $CF_CERT / $CF_KEY: HTTP :80 only."
    echo "Put them there and re-run to enable HTTPS on :443."
fi

if [[ $OS == windows ]]; then
    HARDEN="$APACHE_ROOT/conf/extra/${SITE_NAME}-hardening.conf"
elif [[ $FAMILY == debian ]]; then
    a2dissite 000-default >/dev/null 2>&1 || true
    a2ensite "${SITE_NAME}" >/dev/null
    HARDEN=/etc/apache2/conf-available/barrven-hardening.conf
else
    HARDEN=/etc/httpd/conf.d/barrven-hardening.conf
fi
# Hide Apache/PHP version details.
cat > "$HARDEN" <<'EOF'
ServerTokens Prod
ServerSignature Off
EOF
[[ $FAMILY == debian ]] && a2enconf barrven-hardening >/dev/null || true

# --- PHP settings ------------------------------------------------------------
log "Applying PHP settings"
if [[ $OS == windows ]]; then
    PHP_INI="$PHP_DIR/php.ini"
    # Our settings live at the end of php.ini (later values win); rewritten on re-run.
    sed -i '/^; barrven settings/,$d' "$PHP_INI"
    echo '; barrven settings' >> "$PHP_INI"
elif [[ $FAMILY == debian ]]; then
    PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
    PHP_INI="/etc/php/${PHP_VER}/apache2/conf.d/99-barrven.ini"
    : > "$PHP_INI"
else
    PHP_INI=/etc/php.d/99-barrven.ini
    : > "$PHP_INI"
fi
cat >> "$PHP_INI" <<'EOF'
expose_php = Off
display_errors = Off
log_errors = On
; Tier list bulk uploads: the browser sends a few hundred files in requests of at most 40 files / 60 MB
; (tierlist/upload.js), under Cloudflare's 100 MB request limit. Thumbnails of big photos need the memory.
upload_max_filesize = 64M
post_max_size = 96M
max_file_uploads = 50
memory_limit = 512M
max_execution_time = 120
max_input_time = 300
session.cookie_httponly = 1
session.use_strict_mode = 1
EOF

# --- Project files, .env, permissions ---------------------------------------
log "Preparing storage, .env and permissions"
mkdir -p "$PROJECT_DIR"/storage/{db,uploads,logs,sessions,backups}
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

if [[ $OS == windows ]]; then
    # The Apache service runs as LocalSystem. Lock .env and the key to
    # SYSTEM + Administrators; storage/ is writable by SYSTEM, Administrators
    # and the service accounts only (no inherited access for ordinary users).
    # If you run Apache under another account, grant it access here.
    lock() { MSYS2_ARG_CONV_EXCL='*' icacls.exe "$(cygpath -w "$1")" /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' "${@:2}" >/dev/null; }
    lock "$PROJECT_DIR/.env"
    lock "$PROJECT_DIR/storage" '*S-1-5-19:(OI)(CI)M' '*S-1-5-20:(OI)(CI)M'
    [[ $HTTPS_ENABLED -eq 1 ]] && lock "$CF_KEY"
else
# Code is owned by root and read-only to Apache; only storage/ is writable.
chown -R root:root "$PROJECT_DIR"
chmod -R u=rwX,go=rX "$PROJECT_DIR"
chown -R "$WEB_USER:$WEB_USER" "$PROJECT_DIR/storage"
chmod -R u=rwX,g=rX,o= "$PROJECT_DIR/storage"
chmod -R go= "$PROJECT_DIR/storage/sessions"   # not for the backup user, who is in the web group
# .env may contain secrets: readable by root and Apache only.
chown root:"$WEB_USER" "$PROJECT_DIR/.env"
chmod 640 "$PROJECT_DIR/.env"
fi

# --- Validate and start ------------------------------------------------------
log "Checking configuration and (re)starting Apache"
if [[ $OS == windows ]]; then
    "$APACHE_ROOT/bin/httpd.exe" -t
    if ! sc.exe query "$APACHE_SVC" >/dev/null 2>&1; then
        MSYS2_ARG_CONV_EXCL='*' "$APACHE_ROOT/bin/httpd.exe" -k install -n "$APACHE_SVC"
    fi
    MSYS2_ARG_CONV_EXCL='*' sc.exe config "$APACHE_SVC" start= auto >/dev/null
    net.exe stop "$APACHE_SVC" >/dev/null 2>&1 || true
    net.exe start "$APACHE_SVC"
elif [[ $FAMILY == rhel ]]; then
    # SELinux: let Apache write storage/ and read the cert.
    if have getenforce && [[ "$(getenforce)" != Disabled ]] && have semanage; then
        semanage fcontext -a -t httpd_sys_rw_content_t "${PROJECT_DIR}/storage(/.*)?" 2>/dev/null || true
        restorecon -R "$PROJECT_DIR/storage" 2>/dev/null || true
        [[ -d $(dirname "$CF_CERT") ]] && restorecon -R "$(dirname "$CF_CERT")" "$(dirname "$CF_KEY")" 2>/dev/null || true
    fi
    systemctl enable --now php-fpm >/dev/null
    systemctl restart php-fpm
    httpd -t
else
    apache2ctl configtest
fi
if [[ $OS != windows ]]; then
    systemctl enable "$APACHE_SVC" >/dev/null
    systemctl restart "$APACHE_SVC"
fi

# --- Firewall (only if ufw / firewalld is active) ---------------------------
if [[ $OS == windows ]]; then
    log "Opening HTTP/HTTPS in Windows Firewall"
    if ! MSYS2_ARG_CONV_EXCL='*' netsh.exe advfirewall firewall show rule name="Apache HTTP/HTTPS" >/dev/null 2>&1; then
        MSYS2_ARG_CONV_EXCL='*' netsh.exe advfirewall firewall add rule name="Apache HTTP/HTTPS" dir=in action=allow protocol=TCP localport=80,443 >/dev/null
    fi
elif have ufw && ufw status | grep -q "Status: active"; then
    log "Opening HTTP/HTTPS in ufw"
    ufw allow 'Apache Full' >/dev/null || { ufw allow 80/tcp; ufw allow 443/tcp; }
elif have firewall-cmd && firewall-cmd --state >/dev/null 2>&1; then
    log "Opening HTTP/HTTPS in firewalld"
    firewall-cmd --permanent --add-service=http --add-service=https >/dev/null
    firewall-cmd --reload >/dev/null
fi

# --- Smoke test --------------------------------------------------------------
log "Smoke test"
CODE="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: ${DOMAIN}" http://127.0.0.1/ || true)"
echo "GET / -> HTTP ${CODE}"
php -m | grep -Ei '^(pdo_sqlite|sqlite3|fileinfo)$' | sed 's/^/PHP module: /'
# Tier list thumbnails: GD for images, ffmpeg for a video frame. Optional: without them the pages use the full files.
php -m | grep -Eix 'gd' | sed 's/^/PHP module: /' || true
if command -v ffmpeg >/dev/null 2>&1; then echo "ffmpeg: $(command -v ffmpeg)"; else echo "NOTE: ffmpeg not installed: no video thumbnails"; fi
php -m | grep -qix gd || echo "NOTE: PHP gd not installed: no image thumbnails"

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
