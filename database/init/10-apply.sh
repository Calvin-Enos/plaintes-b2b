#!/usr/bin/env bash
# Provisionne les rôles (dont app_user, non-superutilisateur) puis applique 001 en app_owner.
set -euo pipefail
SQL_DIR="${SQL_DIR:-/sql}"
DB="${PGDATABASE:-${POSTGRES_DB:-plaintes}}"

psqlx() { psql -v ON_ERROR_STOP=1 -q -d "$DB" "$@"; }

sed -n '1,/^BEGIN;$/p' "$SQL_DIR/001_schema_rls.sql" | sed '$d' > /tmp/000_provision.sql
sed -n '/^BEGIN;$/,$p' "$SQL_DIR/001_schema_rls.sql" > /tmp/001_migration.sql

psqlx -f /tmp/000_provision.sql
psqlx -c "GRANT CREATE, CONNECT ON DATABASE \"$DB\" TO app_owner" \
      -c "GRANT CREATE ON SCHEMA public TO app_owner" \
      -c "GRANT CONNECT ON DATABASE \"$DB\" TO app_runtime, app_user, app_worker, app_platform"

for r in app_owner app_user app_worker app_platform app_runtime; do
  var="APP_$(echo "$r" | sed 's/^app_//' | tr '[:lower:]' '[:upper:]')_PASSWORD"
  if [ -n "${!var:-}" ]; then
    psqlx -c "ALTER ROLE $r PASSWORD '${!var}'"
  fi
done

( echo "SET ROLE app_owner;"; cat /tmp/001_migration.sql ) | psqlx
echo "migration 001 appliquée (rôle applicatif app_user)"
