# GitHub flow, CI and deploys

One flow, the same in every project (CampaignsHub, digitalSmart, مهتم):

```
LOCAL → PUSH → PR → CI → MERGE TO develop → STAGING (when available) → PRODUCTION (when approved)
```

| | |
|---|---|
| `feat/*` | all development. Branch from `develop`, open a PR into `develop`. |
| `develop` | the integration branch. CI runs on every PR and on every push. |
| `main` | releases only. Never touched by development. |

## CI is separate from deploy

**`ci.yml` — "CI"** runs on every pull request and on every push to `develop` and `main`.
It calls three reusable workflows. There is no fourth "verdict" job: the run's own conclusion
is the verdict (see below).

| Job | What it runs | When |
|---|---|---|
| Backend | Pint, composer validate, migrations, PHPUnit (PostgreSQL), tenant isolation | every pull request, push and manual run |
| Frontend | ESLint, TypeScript (strict), Vitest, front-door nginx check, production build | every pull request, push and manual run |
| End-to-end | Playwright against the real API and the real SPA, synchronous queue | push to `develop` and `main`, a pull request into `main`, a `release/*` pull request, a manual run. **Not** on a feature pull request into `develop` |

**Why the browser suite is not on every feature pull request.** Measured on 2026-12-23 from the
logs of successful runs: Playwright took 65-96 minutes of runner time, Backend 8-12 and Frontend
2 (about 90% of every run), and with only about five jobs running at once and 22 runs queued, the
short jobs waited 4-28 minutes behind browser suites. A feature pull request therefore runs
Backend + Frontend on every push, and the run summary says in words that the browser suite was
intentionally not run. Nothing reaches `main` without it: it runs on the push to `develop`, on the
release pull request and on the `main` commit itself, and the production gate (below) refuses a run
whose Playwright job did not succeed — a skipped job concludes `success`, so the gate checks the job,
not only the run.

**The browser suite is six shards.** Measured on main run 51758756941 (2026-12-25): Backend 16 min, Frontend 5 min, Playwright
97 min on one worker, so the deploy gate waited about 98 minutes for one job. Playwright runs as six jobs, `Playwright (1/6)` to
`(6/6)`, each with its own PostgreSQL, Redis, API and SPA (`--shard=i/6`, split by test file, one worker inside a shard), so the
specs' reseeding never collides. The production gate requires EVERY job named Playwright to have passed (`scripts/ci/ci-is-green.sh`,
pinned by `DeploymentSourceOfTruthTest`): one green shard never stands for the rest, no project, spec or test is dropped.

First sharded run (release candidate, CI 51789344606, four shards): wall 69 min. The tests themselves were balanced
(31, 34, 33 and 21 minutes of test time); the 69 came from one shard whose `playwright install --with-deps` waited 34 minutes
on a slow Ubuntu mirror (apt fetched at 283 kB/s) while the others took 30 seconds. So the fix is two things, not file
balancing: six shards (about 120 minutes of test time over six, about 20-23 minutes each) and a bounded, retried browser
install (four minutes per try, three tries). Expected CI for a release or main commit: about 25-30 minutes. Runner cost: six
setups instead of four (about 1.5 minutes each), and eight jobs at once with Backend and Frontend; whether the account runs
eight at once is not verified, six ran together on 2026-12-25. Playwright 1.63 splits by test count, not duration, so a
duration-weighted split is the next step if one shard keeps running long.

**The verdict is the run's conclusion.** The old `CI result` job only read the other three, but it
needed a runner of its own and stayed `queued` for up to 28 minutes after everything else had
finished. A failed or timed-out job fails the run; a skipped browser suite on a feature pull request
does not, and says so in the summary. `ci.yml` keeps one group per `main` commit that is never
cancelled; pull requests and `develop` still cancel the superseded run.

CI decides whether the code is healthy. **GREEN means the code is sound.** Nothing about a
server, a secret or a domain can make it red.

**`deploy-staging.yml`** (push to `develop`, or by hand) never runs tests. It asks one question —
are `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY`, `STAGING_PATH` and the variable `STAGING_DOMAIN` set?

- not set → the run ends with **STAGING NOT CONFIGURED** (job summary + a notice annotation).
  Nothing was deployed, and nothing about `develop`'s health changes;
- set → it waits for CI on that commit (`scripts/ci/ci-is-green.sh`), deploys only a commit CI
  passed, and verifies the new build over HTTPS. **A deploy that is attempted and fails is red.**

**CI takes hours, on purpose:** the end-to-end job runs the whole suite on every browser with one
worker (limit 180 minutes), and the deploy workflows wait up to 200 minutes for its answer.
`DeploymentSourceOfTruthTest` keeps the three limits in order.

**`deploy-production.yml`** runs automatically on every push/merge to `main` (jobs: `branch`, `verify`, `gate` = wait for CI of that exact commit without the lock, `deploy` = the only job under the `deploy-production` lock); `workflow_dispatch`
with the confirmation `deploy` remains available for an explicit re-run. It runs only when the owner
has set the variable `PRODUCTION_ENABLED=true` after the server,
domain, HTTPS, secrets and backups exist (`docs/PRODUCTION_RUNBOOK.md`); otherwise it ends with
**PRODUCTION NOT CONFIGURED**. It refuses a commit CI has not passed.

## The release train (owner decision, 23 December 2026)

Development and delivery are two tracks. Development never stops; releases go out one at a time.

**Rule: no release pull request to `main` is opened or merged while a production deploy is queued or in
progress.** Check first:

```bash
gh run list --workflow deploy-production.yml --repo digitalalharbi/leadflow-crm --limit 5
```

A release PR waits while any run is `queued`, `pending` or `in_progress`, and until the last deploy's job summary
reads `EVIDENCE: COMPLETE` (see below). `develop` keeps taking merges the whole time.

### What changed in the pipeline, and why (evidence from 2026-12-23)

| Observed | Cause | Fix |
|---|---|---|
| CI of `4a62c3a6` on main ended `cancelled` after 24 minutes; its deploy then said "CI is not green" | `ci.yml` grouped by branch with `cancel-in-progress: true`, so the next push to main cancelled the CI the deploy was waiting for | On main every commit has its own CI group (its SHA) and is never cancelled. Pull requests and develop still cancel a superseded run |
| Deploy `12ea2402` ended `cancelled` while `755dce22` was deploying | The workflow-level lock also covered the hours spent waiting for CI; GitHub keeps one pending run per group and cancels the older | The lock is on the `deploy` job only. The CI gate is its own job and holds no lock. A deploy in flight is never cancelled; of those waiting only the newest is kept |
| Older green commits could deploy one after another | Nothing compared a queued run with the head of main | The gate stops waiting as soon as main moves on (`green=superseded`), and the deploy job re-checks after it gets the lock: a stale run ships nothing and says `SUPERSEDED`. The newest run ships everything before it |
| A red run for "CI not finished" | Every non-answer was `green=false` | `ci-is-green.sh` prints `true`, `false` (CI failed: red), `cancelled`, `pending` (CI did not finish), `blocked` (billing), `superseded`. Only `false` turns the run red; the others end with a `NOT DEPLOYED` or `SUPERSEDED` heading in the summary. Green on a gate never means deployed |
| Verification meant reading a long log | Verdicts were in the SSH output only | `scripts/ci/deploy-evidence.sh` writes one table to the job summary: SERVING, SMOKE, FIRST_CLIENT_SMOKE, RESTORE CHECK, MIGRATIONS and `EVIDENCE: COMPLETE` or `INCOMPLETE`. "Not reported" is never shown as PASS |

### Why runs sit queued or pending

Measured on 23 December 2026 from the jobs of the last 12 CI runs: a job waited for a runner **301 s on
average, 1375 s at most** (end-to-end), 358 s / 1096 s (frontend), 202 s / 814 s (backend). The deploy's own
jobs waited 468 s and 1339 s (`branch`, `verify` of run 51392773505). At that moment 16 runs were in progress or
queued, most of them pull-request CI runs, each starting a job that holds a runner for up to 180 minutes (the
end-to-end suite). The repository is public, so this is not billing; it is the number of jobs GitHub runs at once
for the account, spent on pull-request end-to-end runs while the release waits for a runner. Nothing in the
repository can raise that limit.

What the repository does about it, without weakening a gate: main's CI is no longer cancelled and restarted, the
deploy's pre-flight and CI gate run in parallel, a stale deploy gives its runner back at once, and a superseded
pull-request CI is still cancelled. What it deliberately does not do: skip or shorten end-to-end on main. If the
owner wants faster releases, the options are fewer simultaneous pull-request CI runs during a release, or a larger
runner; both are the owner's decision.

### Recovering

- CI `cancelled` for a main commit (someone cancelled it): `gh workflow run ci.yml --ref main`, then re-run the
  failed deploy. The gate reads the newest CI run of that exact commit.
- Gate says `NOT DEPLOYED — CI did not finish`: wait for CI, re-run the deploy.
- Never push to `main` to "nudge" a deploy; that is what the release rule above forbids.

## Status words

```
GREEN    healthy
AMBER    waiting, or not configured yet — a state to fix, never a failure
BLOCKED  GitHub Actions cannot start (billing) — not a failure of the code
RED      a real failure: a test, a build, a workflow, or a deploy that was attempted and failed
```

A missing VPS, secret or credential is **AMBER**. A billing hold is **BLOCKED — BILLING**: the jobs
never start, so nothing is known about the code, and the workflows are not changed to hide that.

```bash
./scripts/github-status.sh          # Repository, Fetch, Push, PR flow, Backend/Frontend/E2E CI,
                                    # Develop, Latest commit, Staging, Production
./scripts/github-status.sh --json
```

It exits non-zero only when something is RED. It is read-only.

## What is the same across the three systems, and what is not

| | CampaignsHub | digitalSmart | مهتم |
|---|---|---|---|
| CI workflow name | `CI` | `CI` | `CI` |
| CI jobs | backend / frontend (+ e2e) | backend / frontend / e2e | backend / frontend / e2e (e2e not on feature PRs) |
| CI triggers | pull request | PR, push `main`, merge queue | PR, push `develop` and `main` |
| Deploy separate from CI | yes | yes | yes |
| Production trigger | push to `main` | push to `main`, gated by `PRODUCTION_ENABLED` | push to `main`, gated by `PRODUCTION_ENABLED` |
| "Not configured" | — | `awaiting` job (success + summary) | `config`/`awaiting` job (success + notice) |
| Integration branch | `main` | `main` | `develop` (`main` = releases) |
| Branch protection / required checks | public repo: available | public repo: available | **unavailable on this plan** (private repo) — the PR flow is a convention until the plan allows it |
| Actions minutes | public: free | public: free | private: **billing applies** |

The deliberate branch difference is that مهتم keeps `develop` as the integration branch and
`main` for releases. A merge to `main` is the production trigger.

## Release speed: what was measured and what is proposed (2026-12-25)

Measured from the last 40 CI runs on pushes to `develop`: 39 were cancelled by the next merge and 1 was still
running, so `develop` never shows a finished browser-suite result. Each of those runs started Backend, Frontend and
End-to-end first, so their runner time was spent and produced no verdict. Dependency caches (composer, npm,
Playwright browsers) already exist in the workflows, so nothing more is gained there.

Done: the browser suite runs as four shards (#691); the gate needs every shard green.

Proposed, needs the owner (each changes where a gate runs, none is applied here):

1. **Merge to `develop` in batches.** One merge after another cancels the previous run; a batch of five merges costs
   one CI run, not five cancelled ones. This changes habit, not a gate.
2. **No End-to-end on pushes to `develop`; keep it on the release pull request and on `main`.** The suite never
   finishes there today (39 of 40 cancelled), so it protects nothing, and it competes with the release run for
   runners. Backend and Frontend stay on every push.
3. **Reuse the release pull request's browser result on `main` for the same tree.** A merge commit whose tree hash
   equals the tree of the release head that passed Playwright has the same files, so re-running 4 shards finds
   nothing new. It is safe only if `ci-is-green.sh` compares `git rev-parse <main>^{tree}` with the tree of the
   passing run's head and refuses on any difference (a hotfix pushed to `main`, or a merge that is not
   tree-identical, still runs in full). Not implemented: it changes the production gate, so it waits for the
   owner's decision.
4. **Parallel PHPUnit** (about 15 minutes) through `paratest` with one database per process. Needs a test-isolation
   check first (shared Redis keys, fixed ports); not attempted.

## The release head is pinned (2026-12-25)

While a release candidate is cut (`release/*`), its head is fixed: nothing is pushed to that branch except a fix for
a failure. New merges go to `develop` only, after the cut, and travel in the next release. No pull request to `main`
is opened while a production deploy is queued or running (`gh run list --workflow deploy-production.yml`).
