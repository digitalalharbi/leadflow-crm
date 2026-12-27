#!/usr/bin/env bash
# End-of-batch cleanup for one agent's worktree. Dry run by default; --apply deletes.
#   usage: scripts/dev-clean.sh [--apply] [--db-prefix leadflow_<agent>_]
# Removes only: this worktree's browser run output and build leftovers, and test databases whose name starts
# with the prefix you pass. It never touches another worktree, /tmp/counts-composer-cache (the install depends on
# it, Packagist is blocked), vendor/, node_modules/, or any database without your prefix.
set -euo pipefail

apply=0
prefix=""
while [ $# -gt 0 ]; do
  case "$1" in
    --apply) apply=1 ;;
    --db-prefix) prefix="${2:?prefix}"; shift ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
  shift
done

root="$(git rev-parse --show-toplevel)"
cd "$root"

targets=(frontend/e2e/.results frontend/e2e/.report frontend/dist-pwa frontend/playwright-report frontend/test-results backend/storage/logs/laravel.log)
for t in "${targets[@]}"; do
  [ -e "$t" ] || continue
  size="$(du -sh "$t" 2>/dev/null | cut -f1)"
  if [ "$apply" = 1 ]; then rm -rf -- "$t"; echo "removed $t ($size)"; else echo "would remove $t ($size)"; fi
done

if [ -n "$prefix" ]; then
  case "$prefix" in
    leadflow_?*_) ;;
    *) echo "refusing prefix '$prefix': it must look like leadflow_<agent>_" >&2; exit 2 ;;
  esac
  for db in $(psql -XAtc "select datname from pg_database where datname like '${prefix//_/\\_}%'" postgres 2>/dev/null || true); do
    if [ "$apply" = 1 ]; then dropdb --if-exists "$db" && echo "dropped database $db"; else echo "would drop database $db"; fi
  done
fi

[ "$apply" = 1 ] || echo "dry run: pass --apply to delete"
