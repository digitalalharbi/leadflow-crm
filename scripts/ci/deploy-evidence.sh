#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# One read to know what a production deploy proved.
#
#   scripts/ci/deploy-evidence.sh <expected-sha> <deploy-log> [smoke-log]
#
# Reads the output the deploy and the smoke test already printed and writes a short table to
# the job summary (GITHUB_STEP_SUMMARY, or stdout): the commit being served, SMOKE,
# FIRST_CLIENT_SMOKE, RESTORE CHECK and the migrations that ran. A value that is not in the
# logs reads "not reported" — never PASS. It extracts names and verdicts only, never copies
# a log line, so no value from the server can reach the summary. Always exits 0: it records,
# it does not decide (the deploy step already did).
# ---------------------------------------------------------------------------
set -uo pipefail

EXPECTED="${1:?expected sha}"
DEPLOY_LOG="${2:?deploy log}"
SMOKE_LOG="${3:-/dev/null}"
OUT="${GITHUB_STEP_SUMMARY:-/dev/stdout}"

strip() { sed -e 's/\x1b\[[0-9;]*[A-Za-z]//g' -e 's/\r//g' "$1" 2>/dev/null || true; }
DEPLOY="$(strip "$DEPLOY_LOG")"
SMOKE="$(strip "$SMOKE_LOG")"

# Serving: the line the deploy prints once the commit that answers over HTTP is the one shipped.
SERVING="$(printf '%s\n' "$DEPLOY" | sed -n 's/.*Healthy after [0-9]*s, serving \([0-9a-f]\{8\}\).*/\1/p' | tail -1)"
NOT_ASSERTED="$(printf '%s\n' "$DEPLOY" | grep -c 'release not asserted' || true)"

verdict() { # $1 text, $2 pass pattern, $3 fail pattern
  if printf '%s\n' "$1" | grep -Eq "$2"; then echo PASS
  elif printf '%s\n' "$1" | grep -Eq "$3"; then echo FAIL
  else echo "not reported"; fi
}

SMOKE_V="$(verdict "$SMOKE" '^SMOKE: PASS|SMOKE: PASS' 'SMOKE: FAIL')"
FIRST_V="$(verdict "$DEPLOY" 'FIRST_CLIENT_SMOKE=PASS' 'FIRST_CLIENT_SMOKE=FAIL')"
RESTORE_V="$(verdict "$DEPLOY" 'RESTORE CHECK: PASS' 'RESTORE CHECK: FAIL|RESTORE_CHECK=FAIL')"

# Migrations: the block between "Running migrations" and "Rebuilding caches".
BLOCK="$(printf '%s\n' "$DEPLOY" | awk '/Running migrations/{on=1;next} /Rebuilding caches/{on=0} on')"
if [ -z "$BLOCK" ]; then
  MIG="not reported"
elif printf '%s\n' "$BLOCK" | grep -qi 'nothing to migrate'; then
  MIG="nothing to migrate"
else
  N="$(printf '%s\n' "$BLOCK" | grep -Ec '[0-9_]{10,}.*\bDONE\b' || true)"
  MIG="${N} DONE"
fi

if [ "${SERVING:-}" = "${EXPECTED:0:8}" ]; then SERVE_V="${SERVING} (matches the commit shipped)"
elif [ -n "${SERVING:-}" ]; then SERVE_V="${SERVING} (DIFFERENT from ${EXPECTED:0:8})"
elif [ "$NOT_ASSERTED" -gt 0 ]; then SERVE_V="not asserted (DEPLOY_SECRET unset on the server)"
else SERVE_V="not reported"; fi

COMPLETE=no
[ "${SERVING:-}" = "${EXPECTED:0:8}" ] && [ "$SMOKE_V" = PASS ] && [ "$FIRST_V" = PASS ] && [ "$RESTORE_V" = PASS ] && COMPLETE=yes

{
  echo "### Deploy evidence — ${EXPECTED:0:8}"
  echo ""
  echo "| Check | Result |"
  echo "|---|---|"
  echo "| SERVING | ${SERVE_V} |"
  echo "| SMOKE | ${SMOKE_V} |"
  echo "| FIRST_CLIENT_SMOKE | ${FIRST_V} |"
  echo "| RESTORE CHECK | ${RESTORE_V} |"
  echo "| MIGRATIONS | ${MIG} |"
  echo ""
  if [ "$COMPLETE" = yes ]; then echo "EVIDENCE: COMPLETE — serving the commit shipped, all three checks passed."
  else echo "EVIDENCE: INCOMPLETE — do not call this release verified; read the rows above."; fi
} >> "$OUT"

[ "$COMPLETE" = yes ] || echo "::warning title=Deploy evidence incomplete::${EXPECTED:0:8}: serving=${SERVE_V}; smoke=${SMOKE_V}; first-client=${FIRST_V}; restore=${RESTORE_V}"
exit 0
