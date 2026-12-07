#!/usr/bin/env bash
#
# Set up the read-only backup user on the server (run as root, idempotent).
#
#   sudo bash deploy/backup-user.sh --key ~/backup_key.pub [--from 203.0.113.7] [--include-env]
#
# --key          Public key of the machine that pulls backups (file or the key text).
# --from         Only accept that key from this IP or CIDR (recommended).
# --include-env  Also hand over .env in the backup (it holds API and SMTP secrets).
#
# What it creates:
#   * user "bvbackup": no password, member of the web user's group (so it can
#     read storage/, which is u=rwX,g=rX,o=), never able to write there.
#   * /usr/local/sbin/barrven-backup-serve: the only thing its key can run.
#   * an authorized_keys entry with restrict + forced command (+ from=).
# The key cannot open a shell, forward ports or run any other command. The
# server holds no credentials for the backup store: the puller reaches in.

set -euo pipefail

BK_USER=bvbackup
HOME_DIR=/var/lib/barrven-backup
SERVE=/usr/local/sbin/barrven-backup-serve
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="${PROJECT_DIR:-$(dirname "$SCRIPT_DIR")}"
WEB_USER="${WEB_USER:-www-data}"

die() { echo "ERROR: $*" >&2; exit 1; }

KEY=""; FROM=""; INCLUDE_ENV=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        --key) KEY="${2:-}"; shift 2 ;;
        --from) FROM="${2:-}"; shift 2 ;;
        --include-env) INCLUDE_ENV=1; shift ;;
        *) die "Unknown option $1" ;;
    esac
done

[[ $EUID -eq 0 ]] || die "Run as root."
[[ -n $KEY ]] || die "Pass --key <public key file or text>."
[[ -f $KEY ]] && KEY="$(head -n1 "$KEY")"
[[ $KEY =~ ^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp[0-9]+)\ [A-Za-z0-9+/=]+ ]] || die "That does not look like a public key."
[[ $KEY == *$'\n'* || $KEY == *\"* ]] && die "Key must be a single line without quotes."
[[ -z $FROM || $FROM =~ ^[0-9a-fA-F:./,]+$ ]] || die "--from must be an IP or CIDR."
command -v sqlite3 >/dev/null || die "sqlite3 is required (apt install sqlite3)."
getent group "$WEB_USER" >/dev/null || die "No group $WEB_USER (set WEB_USER=...)."

if ! id "$BK_USER" >/dev/null 2>&1; then
    useradd --system --home-dir "$HOME_DIR" --create-home --shell /bin/bash \
        --comment "barrven.com read-only backup" "$BK_USER"
fi
usermod -aG "$WEB_USER" "$BK_USER"
passwd -l "$BK_USER" >/dev/null
chown "$BK_USER:$BK_USER" "$HOME_DIR"
chmod 700 "$HOME_DIR"

install -o root -g root -m 755 "$SCRIPT_DIR/backup-serve.sh" "$SERVE"

{
    echo "# Managed by deploy/backup-user.sh"
    echo "PROJECT_DIR=$PROJECT_DIR"
    echo "INCLUDE_ENV=$INCLUDE_ENV"
} > /etc/barrven-backup.conf
chmod 644 /etc/barrven-backup.conf

# .env is root:web-group 640, so the group can read it; storage/ already is.
mkdir -p "$HOME_DIR/.ssh"
opts="restrict,command=\"$SERVE\""
[[ -n $FROM ]] && opts="from=\"$FROM\",$opts"
printf '%s %s\n' "$opts" "$KEY" > "$HOME_DIR/.ssh/authorized_keys"
chown -R "$BK_USER:$BK_USER" "$HOME_DIR/.ssh"
chmod 700 "$HOME_DIR/.ssh"
# Root owns authorized_keys so the user itself cannot loosen the restrictions.
chown root:"$BK_USER" "$HOME_DIR/.ssh/authorized_keys"
chmod 640 "$HOME_DIR/.ssh/authorized_keys"
chown root:root "$HOME_DIR/.ssh"; chmod 755 "$HOME_DIR/.ssh"

echo "Backup user '$BK_USER' ready."
echo "Test from the puller: ssh -i <key> $BK_USER@<droplet> | tar -t | head"
