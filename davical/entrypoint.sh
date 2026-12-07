#!/bin/bash
# Prepares the existing DAViCal database and starts FrankenPHP.
set -euo pipefail

: "${DAVICAL_DB_HOST:=davical-db}"
: "${DAVICAL_DB_PORT:=5432}"
: "${DAVICAL_DB_NAME:=davical}"
: "${DAVICAL_APP_USER:=davical_app}"
: "${DAVICAL_DBA_USER:=davical_dba}"
: "${DAVICAL_APP_PASSWORD:?DAVICAL_APP_PASSWORD must be set}"

export PGHOST="$DAVICAL_DB_HOST" PGPORT="$DAVICAL_DB_PORT"

echo "Waiting for PostgreSQL at $PGHOST:$PGPORT ..."
until pg_isready -q -d "$DAVICAL_DB_NAME"; do sleep 1; done

# Roles from the dump have no password – set them with the superuser (idempotent).
if [[ -n "${POSTGRES_USER:-}" && -n "${POSTGRES_PASSWORD:-}" && -n "${DAVICAL_DBA_PASSWORD:-}" ]]; then
  echo "Setting passwords for $DAVICAL_APP_USER / $DAVICAL_DBA_USER ..."
  PGPASSWORD="$POSTGRES_PASSWORD" psql -v ON_ERROR_STOP=1 -q \
    -U "$POSTGRES_USER" -d "$DAVICAL_DB_NAME" \
    -v app="$DAVICAL_APP_USER" -v app_pw="$DAVICAL_APP_PASSWORD" \
    -v dba="$DAVICAL_DBA_USER" -v dba_pw="$DAVICAL_DBA_PASSWORD" <<'SQL'
ALTER ROLE :"app" WITH LOGIN PASSWORD :'app_pw';
ALTER ROLE :"dba" WITH LOGIN PASSWORD :'dba_pw';
SQL
fi

# Bring the schema up to the installed DAViCal version (patches, functions, grants).
if [[ "${DAVICAL_SKIP_DB_UPDATE:-false}" != "true" ]]; then
  : "${DAVICAL_DBA_PASSWORD:?DAVICAL_DBA_PASSWORD must be set}"
  echo "Updating DAViCal database schema ..."
  /usr/share/davical/dba/update-davical-database \
    --dbhost "$DAVICAL_DB_HOST" --dbport "$DAVICAL_DB_PORT" --dbname "$DAVICAL_DB_NAME" \
    --dbuser "$DAVICAL_DBA_USER" --dbpass "$DAVICAL_DBA_PASSWORD" \
    --appuser "$DAVICAL_APP_USER" --owner "$DAVICAL_DBA_USER"
fi

# Custom CA for ldaps/StartTLS, if present
if [[ -f /etc/ldap-ca/ca.pem ]]; then
  export LDAPTLS_CACERT=/etc/ldap-ca/ca.pem
fi

exec "$@"
