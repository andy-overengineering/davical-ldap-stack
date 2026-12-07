#!/bin/bash
# Sidecar: daily backup at DAVICAL_BACKUP_TIME (local time, TZ).
set -uo pipefail

AT="${DAVICAL_BACKUP_TIME:-00:30}"
BACKUP_DIR="${BACKUP_DIR:-/backups}"
RETRY="${DAVICAL_BACKUP_RETRY:-300}"
DIR="$(dirname "$0")"

echo "Waiting for PostgreSQL at ${PGHOST:-?} ..."
until pg_isready -q; do sleep 2; done

# Catch up: if there is no backup since the last scheduled time
# (e.g. the host was off at 00:30), create one right away.
last_due=$(date -d "today $AT" +%s)
(( last_due > $(date +%s) )) && last_due=$(date -d "yesterday $AT" +%s)
newest=$(cd "$BACKUP_DIR" 2>/dev/null && ls -1 davical-????????-??????.sql.gz 2>/dev/null | sort | tail -n1)
# Time from the file name (not mtime – that changes when copying)
ts=${newest:8:15}   # YYYYmmdd-HHMMSS
if [[ -z "$newest" ]] || (( $(date -d "${ts:0:8} ${ts:9:2}:${ts:11:2}:${ts:13:2}" +%s) < last_due )); then
  echo "[$(date -Is)] Last scheduled backup is missing – catching up."
  bash "$DIR/backup.sh" || echo "[$(date -Is)] Catch-up failed" >&2
fi

while true; do
  next=$(date -d "today $AT" +%s)
  (( next <= $(date +%s) )) && next=$(date -d "tomorrow $AT" +%s)
  echo "[$(date -Is)] Next backup: $(date -d "@$next" -Is)"
  sleep $(( next - $(date +%s) ))
  until bash "$DIR/backup.sh"; do
    echo "[$(date -Is)] Retrying in ${RETRY}s" >&2
    sleep "$RETRY"
  done
done
