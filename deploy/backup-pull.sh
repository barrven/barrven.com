#!/usr/bin/env bash
#
# Pull a backup of barrven.com's storage onto THIS machine (your home
# computer, not the server) and store it, encrypted, in a restic repository
# such as Cloudflare R2. The server has no access to the repository.
#
#   bash backup-pull.sh [--init]      --init creates the restic repo (first run only)
#
# Needs: ssh, tar, restic, and sqlite3 (to verify the databases).
# Settings come from ~/.config/barrven-backup.env (or $BARRVEN_BACKUP_ENV):
#
#   SSH_HOST=203.0.113.5                  # the droplet
#   SSH_USER=bvbackup
#   SSH_KEY=$HOME/.ssh/barrven_backup     # key whose public half you gave backup-user.sh
#   RESTIC_REPOSITORY=s3:https://<account-id>.r2.cloudflarestorage.com/<bucket>
#   RESTIC_PASSWORD_FILE=$HOME/.config/barrven-restic-password
#   AWS_ACCESS_KEY_ID=...                 # R2 API token, scoped to the one bucket
#   AWS_SECRET_ACCESS_KEY=...
#   AWS_DEFAULT_REGION=auto
#   HEALTHCHECK_URL=https://hc-ping.com/<uuid>   # optional dead-man's switch
#   KEEP="--keep-daily 7 --keep-weekly 4 --keep-monthly 6"   # optional
#
# Keep that file private (chmod 600). Schedule it with cron/launchd/systemd,
# e.g.  30 3 * * *  bash /path/to/backup-pull.sh >> ~/barrven-backup.log 2>&1
# A run that fails, or does not run, never pings the health check.

set -euo pipefail
umask 077

CONF="${BARRVEN_BACKUP_ENV:-$HOME/.config/barrven-backup.env}"
[[ -f $CONF ]] || { echo "Missing $CONF" >&2; exit 1; }
set -a; . "$CONF"; set +a
: "${SSH_HOST:?}" "${SSH_USER:=bvbackup}" "${SSH_KEY:?}" "${RESTIC_REPOSITORY:?}"
KEEP="${KEEP:---keep-daily 7 --keep-weekly 4 --keep-monthly 6}"

for c in ssh tar restic sqlite3; do
    command -v "$c" >/dev/null || { echo "Missing $c" >&2; exit 1; }
done

if [[ ${1:-} == --init ]]; then
    restic init
    exit 0
fi

# One run at a time.
LOCK="${TMPDIR:-/tmp}/barrven-backup.lock.d"
mkdir "$LOCK" 2>/dev/null || { echo "Another backup is running ($LOCK)" >&2; exit 1; }
work="$(mktemp -d)"
trap 'rm -rf "$work" "$LOCK"' EXIT

log() { printf '%s %s\n' "$(date '+%F %T')" "$*"; }

# 1. Pull. The server ignores arguments and always sends one tar stream.
log "Pulling from $SSH_USER@$SSH_HOST"
ssh -i "$SSH_KEY" -o IdentitiesOnly=yes -o BatchMode=yes \
    -o StrictHostKeyChecking=yes "$SSH_USER@$SSH_HOST" \
    | tar -x --no-same-owner --no-same-permissions -C "$work"

# 2. Verify before trusting. The source may be a damaged or hostile machine, so
#    never snapshot an empty or odd result over good history.
[[ -d $work/uploads ]] || { echo "Pull has no uploads/ directory" >&2; exit 1; }
[[ -n $(find "$work" -mindepth 1 ! -type f ! -type d -print -quit) ]] \
    && { echo "Pull contains links or special files; refusing" >&2; exit 1; }
n=0
for db in "$work"/db/*.sqlite; do
    [[ -f $db ]] || continue
    [[ "$(sqlite3 -readonly "$db" 'PRAGMA integrity_check;')" == ok ]] \
        || { echo "Integrity check failed: $(basename "$db")" >&2; exit 1; }
    n=$((n + 1))
done
(( n >= 1 )) || { echo "Pull has no databases" >&2; exit 1; }
log "Verified $n databases"

# 3. Snapshot to the repository, then thin out old snapshots.
(cd "$work" && restic backup --tag barrven --host barrven.com .)
# shellcheck disable=SC2086
restic forget --tag barrven --host barrven.com $KEEP --prune

# 4. Spot-check the repository on the first of the month.
[[ $(date +%d) == 01 ]] && restic check

log "Backup complete"
[[ -n ${HEALTHCHECK_URL:-} ]] && curl -fsS -m 20 --retry 3 -o /dev/null "$HEALTHCHECK_URL" || true
