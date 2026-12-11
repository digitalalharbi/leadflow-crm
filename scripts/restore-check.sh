#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Proves a backup can actually be restored — without touching the live database.
#
# Restores the newest (or a named) dump into a throw-away Postgres container
# with no network and compares the migration count with the live database.
# Run ON THE SERVER, from the production folder:
#
#   ./scripts/restore-check.sh production [backup.sql.gz]
#
# restore-db.sh is the real, destructive restore. This is the rehearsal.
# ---------------------------------------------------------------------------
set -Eeuo pipefail

ENVIRONMENT="${1:-production}"
BACKUP="${2:-}"

cd "$(dirname "$0")/.."
COMPOSE_FILE="docker-compose.${ENVIRONMENT}.yml"
ENV_FILE=".env.${ENVIRONMENT}"
[ -f "$ENV_FILE" ] || { echo "Missing ${ENV_FILE}." >&2; exit 1; }

# shellcheck source=lib/env-file.sh
. "scripts/lib/env-file.sh"
load_env_file "$ENV_FILE"

[ -n "$BACKUP" ] || BACKUP="$(ls -1t "./backups/${ENVIRONMENT}/"*.sql.gz 2>/dev/null | head -1 || true)"
[ -n "$BACKUP" ] && [ -f "$BACKUP" ] || { echo "No backup found in ./backups/${ENVIRONMENT}." >&2; exit 1; }
gzip -t "$BACKUP" || { echo "Backup is corrupt: $BACKUP" >&2; exit 1; }

NAME="leadflow-restore-check-$$"
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "==> Restoring $(basename "$BACKUP") into a disposable database"
docker run -d --name "$NAME" --network none -e POSTGRES_PASSWORD=check postgres:16-alpine >/dev/null

# The postgres image starts a temporary server on the unix socket only, runs its init scripts, stops it and starts the
# real one. pg_isready on the socket answers during the temporary server, and the connection is then lost when it stops
# (RESTORE_CHECK=FAIL in the v0.9.16 deploy). The real server is the only one that listens on TCP, so wait on
# 127.0.0.1 (loopback exists even with --network none) and then prove the connection with a real query.
# Bounded: a server that never comes up fails the check instead of hanging the deploy.
psql_in() { docker exec -i -e PGPASSWORD=check "$NAME" psql -h 127.0.0.1 -U postgres "$@"; }
WAIT_SECONDS="${RESTORE_CHECK_WAIT_SECONDS:-90}"
ready=0
for _ in $(seq 1 "$WAIT_SECONDS"); do
  if docker exec "$NAME" pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1 \
    && [ "$(psql_in -Atq -c 'select 1' 2>/dev/null || true)" = "1" ]; then
    ready=1
    break
  fi
  sleep 1
done
if [ "$ready" -ne 1 ]; then
  echo "RESTORE CHECK: FAIL (the disposable database did not accept connections within ${WAIT_SECONDS}s)" >&2
  docker logs --tail 20 "$NAME" >&2 || true
  exit 1
fi

gunzip -c "$BACKUP" | psql_in -q -v ON_ERROR_STOP=1 >/dev/null

count() { psql_in -Atq -c "$1"; }
live() { docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" exec -T postgres psql -Atq -U "$DB_USERNAME" "$DB_DATABASE" -c "$1" | tr -d '\r'; }

restored="$(count 'select count(*) from migrations')"
current="$(live 'select count(*) from migrations')"
tables="$(count "select count(*) from information_schema.tables where table_schema='public'")"

echo "    tables restored:        ${tables}"
echo "    migrations restored:    ${restored}"
echo "    migrations in live db:  ${current}"

# A nightly dump can be one migration behind the live schema right after a
# deploy; it can never be ahead of it, and it can never be empty.
if [ "${restored:-0}" -gt 0 ] && [ "$restored" -le "$current" ]; then
  echo "RESTORE CHECK: PASS ($(basename "$BACKUP"))"
else
  echo "RESTORE CHECK: FAIL" >&2
  exit 1
fi
