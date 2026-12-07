#!/bin/bash
# Creates the roles referenced by the dump and imports a dump.
# Run by the official postgres image only on first initialisation
# (empty data directory).
#
# Which dump:
#  1. DUMP_FILE, if set (DAVICAL_RESTORE_FILE in docker-compose.yaml),
#  2. otherwise the newest backup /dump/backups/davical-YYYYmmdd-HHMMSS.sql.gz,
#     sorted by the timestamp in the name (not by mtime),
#  3. otherwise the original migration dump /dump/davical_dump.sql.
set -euo pipefail

if [[ -z "${DUMP_FILE:-}" ]]; then
  DUMP_FILE=$(cd /dump/backups 2>/dev/null && ls -1 davical-????????-??????.sql.gz 2>/dev/null | sort | tail -n1 || true)
  DUMP_FILE=${DUMP_FILE:+/dump/backups/$DUMP_FILE}
  DUMP_FILE=${DUMP_FILE:-/dump/davical_dump.sql}
fi

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-SQL
  DO \$\$
  BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'davical_dba') THEN
      CREATE ROLE davical_dba LOGIN;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'davical_app') THEN
      CREATE ROLE davical_app LOGIN;
    END IF;
  END
  \$\$;
SQL

if [[ -f "$DUMP_FILE" ]]; then
  echo "Importing $DUMP_FILE into database $POSTGRES_DB ..."
  # ON_ERROR_STOP: a failed import visibly aborts the initialisation.
  # Then empty davical-pgdata/ again, otherwise the next start will not import.
  #
  # Newer pg_dump versions clear the search_path during restore. DAViCal's
  # CHECK constraint on dav_binding calls real_path_exists(), which references
  # "collection" without a schema – with an empty search_path the COPY of
  # dav_binding fails. Hence the search_path is set to public.
  if [[ "$DUMP_FILE" == *.gz ]]; then reader=(gunzip -c); else reader=(cat); fi
  "${reader[@]}" "$DUMP_FILE" \
    | sed "s/^SELECT pg_catalog.set_config('search_path', '', false);$/SET search_path = public, pg_catalog;/" \
    | psql -q -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB"
  echo "Import of $DUMP_FILE finished."
else
  echo "No dump found at $DUMP_FILE – import skipped." >&2
fi
