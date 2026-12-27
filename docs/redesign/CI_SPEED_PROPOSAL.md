# CI and deploy speed-up

**Status 2026-12-26: owner approved items 1, 3 and 5 and the stacked-PR fix; applied in PR #950.** Items 1 (production build) and 3 (affected specs on a PR) are in. Item 5 (duration-weighted shards) is half done: the JSON timing report is written (`e2e/.results/timings.json`, uploaded with each shard's report), but the artifact host is not reachable from the agent network, so no weights were computed yet. Original text below.

# Proposal: faster, steadier CI and deploy (owner decision; nothing here is applied)

Measured on 2026-12-26 from the logs of main run 51951161906 (`66d437d0`, release #795) and the release-branch runs before it. These are gate changes, so they wait for the owner.

## What the numbers say

| Observation | Evidence |
|---|---|
| Six Playwright shards finish in 20-35 minutes each; Backend about 18 minutes; the whole run about 45-50 minutes | shard 3/6: 229 tests in 34.7 min; shard 4/6: 199 tests in 20.1 min |
| One real flake in the run: `cross/safari.spec.ts:50` on Firefox failed once after 33 s (`new-share` not found in 30 s) and passed in 4 s on retry | shard 4/6, job 160623184470; the same test passed on WebKit in 5.5 s |
| The browser suite runs against `npm run dev` (Vite dev server) | `.github/workflows/e2e-tests.yml`, step "Start the SPA" |
| A release took several rounds because failures were found late: three real product or spec faults surfaced only in the browser suite on the release branch (`integration-journey:91`, `marketing-journey:101`, `role-tabs` broker `/kpis` 403) | runs 51884960824, 51885119530, shard 3/6 of `d0bfb53b` |
| Every merge of develop into a release branch restarts about 45 minutes of CI | three restarts on 2026-12-26 |

## Proposals, in order of value for effort

1. **Run E2E against a production build, not the dev server.** `vite build` once per shard (or once, uploaded as an artifact and downloaded by the six shards), then `vite preview`. The first request of a screen no longer compiles dozens of modules, which is the likely cause of the Firefox first-visit timeout (not proven: the log has no Vite timing). It also tests what ships, because production behaviour differs from the dev server (chunking, minification). Risk: the build takes about 1-2 minutes; some specs may rely on dev-only behaviour and need one pass to find out. Reversible: one line in the workflow.
2. **If the owner prefers not to change what E2E runs on: a warm-up step** that requests `/`, `/reports`, `/leads` and `/pipeline` through the dev server before Playwright starts. Smaller change, treats the symptom.
3. **Run the specs added in a pull request on that pull request.** Today a feature PR into `develop` skips E2E, so a new journey spec is first run on the release branch. A path filter (`frontend/e2e/specs/**` changed, or `backend/app/Http/Middleware/**`, `routes/api.php`, `frontend/src/features/**`) would run only the affected specs on the PR: minutes, not 45, and the fault is found by its author, not at release time. Keep the full suite on the release PR and on `main`.
4. **Merge develop into the release branch once, at the end, and only when no shard is queued from an earlier head.** Every extra merge costs a full run. This is a habit, not a gate.
5. **Weight the shards by duration, not by test count.** Shards finish between 20 and 35 minutes; the wall time is the slowest one. Playwright 1.63 splits by count; a recorded duration file per spec would even them out (about 5 minutes saved on the slowest shard). Needs a one-time timing export.
6. **From the earlier measurement (#702) and still open:** skip E2E on pushes to `develop` (39 of the last 40 were cancelled before finishing), and reuse the release PR's browser result on `main` when the tree hash is identical. Both were described in `docs/GITHUB_FLOW.md`.

## What is not proposed

- No test, project or browser is dropped, and no timeout is raised to hide a failure.
- No retry count change: one retry stays, and a flake is reported as a flake in the run summary (it already is: "1 flaky").
- No change to the production gate's rule that every Playwright shard must have succeeded.

## Expected effect (estimate, not measured)

Proposals 1 and 3 together would remove most of the late discoveries and the Firefox first-visit flake; 4 and 5 shorten the release cycle by one or two runs and a few minutes. Together they do not lower the bar: the full suite still gates `main`.

## Measured 2026-12-27 from the jobs API (runs 52010229808, 52009898473, 52009747957; no artifacts needed)

| What | Measured |
|---|---|
| Waiting for a runner before a job starts | Backend 40, 19 and 46 minutes after the run was created; Frontend 56, 28 and 26 minutes |
| Backend job once it runs | 15 to 21 minutes; of that "Run the test suite" 893 to 1269 s, Pint 49 to 83 s |
| Frontend job once it runs | 6 to 10 minutes; "Unit tests" 241 to 425 s, production image build 46 to 70 s, build 32 to 34 s |
| End-to-end on develop pushes | cancelled by the next push in six of six recent runs (run 52015021541 and the five after it) |

Reading: on a pull request the **queue is the dominant cost (19 to 56 minutes), not the work (15 to 21 minutes)**. More jobs per run (splitting Backend into shards) would lengthen the queue and make a run slower, so no Backend split is proposed. What does help, in order:

1. **Stop running the browser suite on pushes to `develop`** (still on `release/*` pull requests, pull requests into `main`, `main` itself and by hand). Six of six recent develop-push runs were cancelled before finishing, so the suite there costs runner time and produces no verdict; the release pull request and `main` still run it on the exact commit that ships. This is a gate-shape change and stays the owner's decision (it is item 6 of the original list).
2. **Parallel PHPUnit (`paratest`)** would cut the 15 to 21 minute test step by a factor of two or three on a four-core runner without adding a job. It needs `brianium/paratest` in `composer.json` and `composer.lock`, and a per-process database; the lock cannot be updated from the agent machine (Packagist is blocked), so it needs a person with network access, plus one check that no test depends on running alone.
3. **Fewer repeated runs of the same tree**: the same code is tested on its pull request, again after the merge, on the release pull request and on `main`. Option: on `main` reuse the release pull request's result when the tree hash is identical (already described in `docs/GITHUB_FLOW.md`).
4. Small and safe: the "Verify tenant isolation" step re-runs `TenantIsolationTest`, which the full suite just ran; it is kept on purpose (a failing isolation test is named on its own), so nothing is removed.

Nothing above weakens a security, permission or isolation test.
