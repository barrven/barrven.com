#!/usr/bin/env bash
#
# Forced SSH command for the read-only backup user (installed by
# deploy/backup-user.sh to /usr/local/sbin/barrven-backup-serve, owned by root).
#
# Whatever the client asks to run is ignored: this script always writes one tar
# stream to stdout, made of
#   db/<module>.sqlite   consistent snapshots (sqlite .backup, opened read-only)
#   uploads/...          storage/uploads as it is
#   logs/...             storage/logs (best effort: an unreadable log is skipped
#                        instead of failing the backup)
#   env                  a copy of .env, only when INCLUDE_ENV=1 in
#                        /etc/barrven-backup.conf
# It runs as an unprivileged user that can only read storage/ (through the
# web user's group), so it cannot change anything on the site.

set -euo pipefail
umask 077

[[ -f /etc/barrven-backup.conf ]] && . /etc/barrven-backup.conf
PROJECT_DIR="${PROJECT_DIR:-/var/www/barrven.com}"
STORAGE="$PROJECT_DIR/storage"
INCLUDE_ENV="${INCLUDE_ENV:-0}"

work="$(mktemp -d "${TMPDIR:-/var/lib/barrven-backup}/snap.XXXXXX")"
trap 'rm -rf "$work"' EXIT
mkdir "$work/db"

shopt -s nullglob
for db in "$STORAGE"/db/*.sqlite; do
    sqlite3 -readonly "$db" ".timeout 10000" ".backup '$work/db/$(basename "$db")'" >&2
done

if [[ $INCLUDE_ENV == 1 && -r "$PROJECT_DIR/.env" ]]; then
    cp "$PROJECT_DIR/.env" "$work/env"
fi

mkdir "$work/logs"
cp -R --no-preserve=mode,ownership "$STORAGE"/logs/. "$work/logs/" 2>/dev/null || true

ls "$work"/db/*.sqlite >/dev/null 2>&1 || { echo "no database snapshots made" >&2; exit 1; }

tar -c -C "$work" . -C "$STORAGE" uploads
