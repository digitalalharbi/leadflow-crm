#!/usr/bin/env bash
# Run ONE heavy command under the shared lock, with a bounded wait, and say who is holding it.
#   usage: scripts/heavy.sh [--wait SECONDS] -- <command ...>        (default wait: 300 s)
# Why: one long command under `flock /tmp/heavy.lock` (a whole test suite, a clock sweep, a browser run) kept every other
# agent waiting 15 minutes for three tests. Rules: one small batch per hold (3 test files at most, one browser spec file
# set), the lock is released between batches, and a wait longer than the limit gives up with a message instead of queueing.
set -uo pipefail
wait=300
if [ "${1:-}" = "--wait" ]; then wait="${2:?seconds}"; shift 2; fi
[ "${1:-}" = "--" ] && shift
[ $# -gt 0 ] || { echo "usage: scripts/heavy.sh [--wait SECONDS] -- <command ...>" >&2; exit 2; }

exec 9>/tmp/heavy.lock
if ! flock -w "$wait" 9; then
  echo "heavy.lock still held after ${wait}s by:" >&2
  ps -eo pid,etimes,args | grep -E "artisan test|vitest|playwright|vite build|composer" | grep -v grep | cut -c1-140 >&2
  echo "Not waiting longer: run a smaller batch later, or ask the holder's agent." >&2
  exit 75
fi
"$@"
