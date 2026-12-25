#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Is CI green for this commit? Used by the deploy workflows so that a deploy
# never ships code CI has not passed — without CI and deploy being one workflow
# (CI decides whether the code is healthy; a deploy only asks).
#
#   scripts/ci/ci-is-green.sh [sha] [max-wait-seconds]
#
# Always exits 0 and prints one line, `green=<state>`, so the caller can branch without
# `continue-on-error`. The states tell "CI failed" apart from "CI has not finished":
#   true        CI finished for this commit and every job passed
#   false       CI finished and something really failed (or timed out, was skipped)
#   cancelled   CI finished as cancelled: it did not give an answer, it did not fail
#   pending     CI was still going at the deadline, or never started: it did not finish
#   blocked     CI could not start (GitHub Actions billing) — not a code failure
#   superseded  only when CI_GATE_BRANCH is set: a newer commit is now the head of that
#               branch, so this commit is no longer the one to ship — the newer one is
#
# Only `true` is green: a caller that ships on anything else is wrong. The other states
# exist so the caller can say what happened instead of calling every non-answer a failure.
#
# CI_GATE_BRANCH=main  also stops waiting as soon as main has moved past this commit, so a
#                      gate for a stale commit gives its runner back instead of waiting hours.
#
# It reads the run that tested this exact commit (a push, or a re-run by hand). A pull
# request whose head is the same commit — main syncing back into develop — tests a merge
# with another branch, so it is not this commit's answer, and starting one must not
# replace it.
#
# When the answer is not true it says why: workflow, each job, its conclusion, how long it
# took and whether it failed, was cancelled, timed out or is pending. To stderr and the job
# summary, so stdout stays the one line.
# ---------------------------------------------------------------------------
set -uo pipefail

SHA="${1:-${GITHUB_SHA:-$(git rev-parse HEAD)}}"
WAIT="${2:-12000}"
REPO="${GITHUB_REPOSITORY:-$(gh repo view --json nameWithOwner -q .nameWithOwner)}"
STARTED=$(date +%s)
DEADLINE=$(( STARTED + WAIT ))
HEARTBEAT="${CI_GATE_HEARTBEAT:-300}"
POLL="${CI_GATE_POLL:-30}"
NEXT_HEARTBEAT=$(( STARTED + HEARTBEAT ))

say() { printf '%s\n' "$*" >&2; [ -z "${GITHUB_STEP_SUMMARY:-}" ] || printf '%s\n\n' "$*" >> "$GITHUB_STEP_SUMMARY"; }

# passed | failed | cancelled | timed out | pending | skipped, from what GitHub reports. A job
# stopped by its own timeout-minutes is reported as `cancelled`; its annotation tells them apart.
classify() {
  local job_id="$1" status="$2" conclusion="$3"

  if [ "$status" != "completed" ]; then echo "pending"; return; fi

  case "$conclusion" in
    success) echo "passed" ;;
    skipped) echo "skipped" ;;
    timed_out) echo "timed out" ;;
    cancelled)
      if gh api "repos/${REPO}/check-runs/${job_id}/annotations" --jq '.[].message' 2>/dev/null | grep -qi 'exceeded the maximum execution time'; then
        echo "timed out"
      else
        echo "cancelled"
      fi
      ;;
    *) echo "failed" ;;
  esac
}

diagnose() {
  local run_id="$1" job_id name status conclusion seconds state

  say "CI gate: workflow \"CI\", run ${run_id} — https://github.com/${REPO}/actions/runs/${run_id} — commit ${SHA}, waited $(( $(date +%s) - STARTED ))s of ${WAIT}s."

  while IFS=$'\t' read -r job_id name status conclusion seconds; do
    [ -n "$job_id" ] || continue
    state="$(classify "$job_id" "$status" "$conclusion")"
    say "- job: ${name} | conclusion: ${conclusion:-none} | elapsed: $(( seconds / 60 ))m$(( seconds % 60 ))s | ${state}"
  done < <(gh api "repos/${REPO}/actions/runs/${run_id}/jobs?per_page=50" --jq '.jobs[] | [.id, .name, .status, (.conclusion // ""), ((((.completed_at // (now | todate)) | fromdate) - ((.started_at // (now | todate)) | fromdate)) | floor)] | @tsv' 2>/dev/null)
}

RUN_ID=""
BRANCH="${CI_GATE_BRANCH:-}"

# Is this commit still the head of the branch it ships from? Unknown (the API said nothing)
# counts as current: a gate must never drop a deploy because a lookup failed.
superseded() {
  [ -n "$BRANCH" ] || return 1
  local head
  head="$(gh api "repos/${REPO}/commits/${BRANCH}" --jq '.sha' 2>/dev/null || true)"
  [ -n "$head" ] && [ "$head" != "$SHA" ] && { HEAD_NOW="$head"; return 0; }
  return 1
}

while :; do
  if superseded; then
    say "Superseded: ${BRANCH} is now at ${HEAD_NOW}, ahead of ${SHA}. This commit is not deployed by this run; the run for ${HEAD_NOW} ships it (and everything before it)."
    echo "green=superseded"
    exit 0
  fi

  ROW="$(gh api "repos/${REPO}/actions/workflows/ci.yml/runs?head_sha=${SHA}&per_page=30" --jq '[.workflow_runs[] | select(.event == "push" or .event == "workflow_dispatch")][0] | select(. != null) | [.id, .status, (.conclusion // "")] | @tsv' 2>/dev/null || true)"

  if [ -n "$ROW" ]; then
    RUN_ID="$(printf '%s' "$ROW" | cut -f1)"; STATUS="$(printf '%s' "$ROW" | cut -f2)"; CONCLUSION="$(printf '%s' "$ROW" | cut -f3)"

    if [ "$STATUS" = "completed" ]; then
      if [ "$CONCLUSION" = "success" ]; then
        # A run whose end-to-end job was skipped (feature pull requests skip it by design) concludes
        # `success` too, but it is not an answer for a commit that ships: the browser suite must have
        # PASSED on this exact commit. Fail closed; a lookup that returned nothing is retried until
        # the deadline rather than counted as a pass or a failure.
        PLAYWRIGHT_OK="$(gh api "repos/${REPO}/actions/runs/${RUN_ID}/jobs?per_page=50" --jq '[.jobs[] | select(.name | test("Playwright"))] | if length > 0 and all(.[]; .conclusion == "success") then length else 0 end' 2>/dev/null || true)"
        if [ -n "$PLAYWRIGHT_OK" ]; then
          if [ "$PLAYWRIGHT_OK" -gt 0 ] 2>/dev/null; then echo "green=true"; exit 0; fi
          say "CI finished green but its end-to-end (Playwright) job did not pass on this commit (skipped or missing). Nothing was deployed."
          diagnose "$RUN_ID"
          echo "green=false"
          exit 0
        fi
      else

      # A job that never starts has no steps and an annotation naming the billing hold.
      BILLING="$(gh api "repos/${REPO}/actions/runs/${RUN_ID}/jobs" --jq '.jobs[] | select(.conclusion=="failure") | .id' 2>/dev/null | head -1 \
        | xargs -I{} gh api "repos/${REPO}/check-runs/{}/annotations" --jq '.[].message' 2>/dev/null | grep -ci 'payments have failed\|spending limit' || true)"

      if [ "${BILLING:-0}" -gt 0 ]; then say "CI could not start: GitHub Actions billing."; echo "green=blocked"; exit 0; fi

      if [ "$CONCLUSION" = "cancelled" ]; then
        say "CI was cancelled before it gave an answer (not a failure). Nothing was deployed. Re-run CI for this commit, then re-run this deploy."
        diagnose "$RUN_ID"
        echo "green=cancelled"
        exit 0
      fi

      say "CI FAILED: ${CONCLUSION:-unknown}. Nothing was deployed."
      diagnose "$RUN_ID"
      echo "green=false"
      exit 0
      fi
    fi

    # Still running, but a job has already really failed: CI's verdict can no longer be green
    # (the run's conclusion is failure as soon as any job fails), so waiting for the end-to-end suite, which
    # takes hours, only holds a runner and the deploy lock. Refuse now. A job that was cancelled
    # or is still pending is not a failure and keeps the gate waiting.
    FAILED_JOB="$(gh api "repos/${REPO}/actions/runs/${RUN_ID}/jobs?per_page=50" --jq '[.jobs[] | select(.conclusion == "failure")] | length' 2>/dev/null || true)"
    if [ "${FAILED_JOB:-0}" -gt 0 ] 2>/dev/null; then
      say "CI FAILED early: a job has failed while the run is still going. Nothing was deployed."
      diagnose "$RUN_ID"
      echo "green=false"
      exit 0
    fi
  fi

  NOW=$(date +%s)

  if [ "$NOW" -ge "$DEADLINE" ]; then
    if [ -n "$RUN_ID" ]; then
      say "CI did not finish within ${WAIT}s (pending). Nothing was deployed."
      diagnose "$RUN_ID"
    else
      say "No CI run for ${SHA} after ${WAIT}s (pending: never started). Nothing was deployed."
    fi

    echo "green=pending"
    exit 0
  fi

  if [ "$NOW" -ge "$NEXT_HEARTBEAT" ]; then
    printf 'Waiting for CI on %s: %ss of %ss, run %s (%s).\n' "$SHA" "$(( NOW - STARTED ))" "$WAIT" "${RUN_ID:-not started}" "${STATUS:-none}" >&2
    NEXT_HEARTBEAT=$(( NOW + HEARTBEAT ))
  fi

  sleep "$POLL"
done
