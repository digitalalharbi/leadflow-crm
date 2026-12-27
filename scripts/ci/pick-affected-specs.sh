#!/usr/bin/env bash
# Prints, space-separated and relative to frontend/, the browser specs a pull request should run on itself.
#   usage: pick-affected-specs.sh <base-ref> [head-ref]
# 1. every spec file the pull request adds or changes;
# 2. the permission, isolation and journey specs when the change touches what they guard: routes, middleware,
#    policies, form requests, tenant scoping and context, controllers, resources, enums (backend) or any frontend source.
# Nothing is skipped on main or on a release: the whole suite still gates those. This only gives the author
# an answer in minutes instead of waiting for the release branch.
set -euo pipefail

BASE="${1:?base ref}"
HEAD="${2:-HEAD}"
cd "$(git rev-parse --show-toplevel)"

# PICK_CHANGED (newline-separated paths) replaces the git diff: it lets a test feed example changes.
if [ -n "${PICK_CHANGED:-}" ]; then
  changed="$PICK_CHANGED"
else
  changed="$(git diff --name-only "origin/${BASE}...${HEAD}" 2>/dev/null || git diff --name-only "${BASE}...${HEAD}")"
fi

picked=()
guard=0

while IFS= read -r f; do
  [ -z "$f" ] && continue
  case "$f" in
    frontend/e2e/specs/*.spec.ts|frontend/e2e/specs/*/*.spec.ts|frontend/e2e/cross/*.spec.ts|frontend/e2e/pwa/*.spec.ts)
      [ -f "$f" ] && picked+=("${f#frontend/}") ;;
    frontend/e2e/*|frontend/playwright.config.ts|backend/routes/*|backend/app/Http/Middleware/*|backend/app/Policies/*|backend/app/Http/Requests/*|backend/app/Models/Concerns/*|backend/app/Models/Scopes/*|backend/app/Support/*|backend/app/Enums/*|backend/app/Http/Controllers/*|backend/app/Http/Resources/*|frontend/src/*)
      guard=1 ;;
  esac
done <<< "$changed"

if [ "$guard" = 1 ]; then
  for f in frontend/e2e/specs/tenant-isolation.spec.ts frontend/e2e/specs/tracking-hub-isolation.spec.ts frontend/e2e/specs/role-tabs.spec.ts frontend/e2e/specs/*-journey.spec.ts; do
    [ -f "$f" ] && picked+=("${f#frontend/}")
  done
fi

printf '%s\n' "${picked[@]}" 2>/dev/null | awk 'NF' | sort -u | tr '\n' ' ' | sed 's/ $//'
