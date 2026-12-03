#!/usr/bin/env bash
# Start the site locally. Pass a port to override 8000:
#   ./serve.sh 8080
# Point at a specific PHP if auto-detection picks the wrong one:
#   PHP=/path/to/php ./serve.sh
#
# XAMPP's htdocs cannot serve this app from a subdirectory (every URL the
# app builds is root-absolute), so this uses PHP's built-in server instead.
# Works on Linux, macOS and Windows (Git Bash / WSL).

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

MIN_ID=80200   # PHP 8.2

# True if $1 is a runnable PHP >= 8.2.
php_ok() {
  [ -n "${1:-}" ] || return 1
  { command -v "$1" >/dev/null 2>&1 || [ -x "$1" ]; } || return 1
  "$1" -r "exit(PHP_VERSION_ID >= $MIN_ID ? 0 : 1);" >/dev/null 2>&1
}

# Print the first usable PHP: $PHP, PATH (plain and versioned names), then
# common install locations (Linux, macOS Homebrew/MacPorts, XAMPP, Laragon,
# WAMP, Windows and WSL drive mounts).
find_php() {
  local c drive

  if [ -n "${PHP:-}" ]; then
    if php_ok "$PHP"; then echo "$PHP"; return 0; fi
    echo "Warning: PHP=$PHP is not a usable PHP 8.2+; searching instead." >&2
  fi

  for c in php php.exe php8.5 php8.4 php8.3 php8.2; do
    if php_ok "$c"; then echo "$c"; return 0; fi
  done

  # Unmatched globs stay literal and simply fail php_ok.
  for c in \
    /usr/bin/php /usr/local/bin/php /snap/bin/php \
    /opt/homebrew/bin/php /opt/homebrew/opt/php*/bin/php \
    /usr/local/opt/php*/bin/php /opt/local/bin/php* \
    /opt/lampp/bin/php /Applications/XAMPP/xamppfiles/bin/php \
    /usr/local/php*/bin/php \
    "${HOME:-/nonexistent}"/.local/bin/php \
    "${HOME:-/nonexistent}"/.phpenv/shims/php \
    "${HOME:-/nonexistent}"/.asdf/shims/php \
    "${HOME:-/nonexistent}"/.phpbrew/php/*/bin/php; do
    if php_ok "$c"; then echo "$c"; return 0; fi
  done

  for drive in c d e; do
    for c in \
      /$drive/xampp/php/php.exe /mnt/$drive/xampp/php/php.exe \
      /$drive/php/php.exe /mnt/$drive/php/php.exe \
      /$drive/laragon/bin/php/php*/php.exe /mnt/$drive/laragon/bin/php/php*/php.exe \
      /$drive/wamp64/bin/php/php*/php.exe /mnt/$drive/wamp64/bin/php/php*/php.exe \
      "/$drive/Program Files/PHP/php.exe" "/mnt/$drive/Program Files/PHP/php.exe" \
      "/$drive/Program Files/PHP/"v*/php.exe "/mnt/$drive/Program Files/PHP/"v*/php.exe \
      /$drive/tools/php*/php.exe /mnt/$drive/tools/php*/php.exe; do
      if php_ok "$c"; then echo "$c"; return 0; fi
    done
  done

  # Scoop / Chocolatey / user-profile installs on Windows.
  for c in \
    "${USERPROFILE:-/nonexistent}"/scoop/apps/php/current/php.exe \
    /c/ProgramData/chocolatey/lib/php/tools/php.exe; do
    if php_ok "$c"; then echo "$c"; return 0; fi
  done

  return 1
}

if ! PHP=$(find_php); then
  echo "Could not find PHP 8.2 or newer. Install it, or point to it with:" >&2
  echo "  PHP=/path/to/php ./serve.sh" >&2
  exit 1
fi

PORT=${1:-8000}

# Create runtime folders on a fresh checkout (git ignores their contents).
mkdir -p storage/db storage/uploads storage/logs

echo "Using $PHP ($("$PHP" -r 'echo PHP_VERSION;'))"
echo "Serving http://localhost:$PORT/   (Ctrl+C to stop)"
exec "$PHP" -S "localhost:$PORT" -t public dev-server.php
