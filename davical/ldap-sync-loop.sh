#!/bin/bash
# Runs the DAViCal LDAP sync periodically (sidecar container).
set -uo pipefail

INTERVAL="${DAVICAL_LDAP_SYNC_INTERVAL:-3600}"
RETRY="${DAVICAL_LDAP_SYNC_RETRY:-60}"

while true; do
  echo "[$(date -Is)] LDAP sync starting ..."
  if php /usr/local/share/davical-ldap-sync.php; then
    sleep "$INTERVAL"
  else
    echo "[$(date -Is)] LDAP sync failed, retrying in ${RETRY}s" >&2
    sleep "$RETRY"
  fi
done
