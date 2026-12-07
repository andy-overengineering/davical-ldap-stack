#!/bin/bash
# One backup of the DAViCal database to $BACKUP_DIR, then clean up.
# Connection via PGHOST/PGUSER/PGPASSWORD/PGDATABASE (from docker-compose.yaml).
set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/backups}"
KEEP_DAYS="${DAVICAL_BACKUP_KEEP_DAYS:-10}"
KEEP_MONTHS="${DAVICAL_BACKUP_KEEP_MONTHS:-6}"

mkdir -p "$BACKUP_DIR"

# Timestamp in local time (TZ), sortable: davical-YYYYmmdd-HHMMSS.sql.gz
name="davical-$(date +%Y%m%d-%H%M%S).sql.gz"
tmp="$BACKUP_DIR/$name.partial"

echo "[$(date -Is)] Backup $name ..."
# Write as .partial first and rename only on success: an aborted backup
# never has a valid name and is never picked for a restore.
if pg_dump | gzip -9 > "$tmp"; then
  mv "$tmp" "$BACKUP_DIR/$name"
  echo "[$(date -Is)] Backup done: $name ($(du -h "$BACKUP_DIR/$name" | cut -f1))"
else
  rm -f "$tmp"
  echo "[$(date -Is)] Backup FAILED" >&2
  exit 1
fi

# --- Retention --------------------------------------------------------------
# Kept are:
#  - all backups of the last KEEP_DAYS days (today included),
#  - one backup per month end for the last KEEP_MONTHS months: the earliest
#    backup of the following month (normally the one from the 1st at 00:30,
#    which holds the state at the end of the last day of the month; if it is
#    missing, the next later one),
#  - always the newest backup.
mapfile -t files < <(cd "$BACKUP_DIR" && ls -1 davical-????????-??????.sql.gz 2>/dev/null | sort)
(( ${#files[@]} )) || exit 0

declare -A keep=()
keep["${files[-1]}"]=1

cutoff=$(date -d "$((KEEP_DAYS - 1)) days ago" +%Y%m%d)
first_of_month=$(date +%Y-%m-01)
months=()
for ((k = 0; k < KEEP_MONTHS; k++)); do
  months+=("$(date -d "$first_of_month -$k month" +%Y%m)")
done

for f in "${files[@]}"; do
  day=${f:8:8}
  [[ "$day" > "$cutoff" || "$day" == "$cutoff" ]] && keep["$f"]=1
done
for ym in "${months[@]}"; do
  for f in "${files[@]}"; do            # sorted: first match = earliest
    if [[ ${f:8:6} == "$ym" ]]; then keep["$f"]=1; break; fi
  done
done

# Remove leftovers of aborted backups (older than 1 day)
find "$BACKUP_DIR" -maxdepth 1 -name 'davical-*.sql.gz.partial' -mmin +1440 -print -delete

for f in "${files[@]}"; do
  if [[ -z "${keep[$f]:-}" ]]; then
    rm -f "$BACKUP_DIR/$f"
    echo "[$(date -Is)] deleted: $f"
  fi
done
