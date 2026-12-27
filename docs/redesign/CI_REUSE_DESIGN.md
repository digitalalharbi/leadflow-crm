# Design: reuse the release pull request's browser result on `main` (option C)

Status: **design only, not applied**. Owner decision (it changes what the production gate reads). Nothing here weakens a test: the same code is proven by the same suite, once.

## Why

The same tree is tested up to four times: on its pull request, after the merge into `develop`, on the `release/*` pull request, and on the `main` push. The browser suite is about 90% of runner time (six shards, 20 to 35 minutes each, after 19 to 56 minutes in the queue). On the `main` push the suite proves nothing the release pull request did not already prove, if the code is byte-identical.

## The identity check

`main` after a release merge is a merge commit. If `develop` already contains all of `main` (it does: `main` is only ever fed by release pull requests and merged back), the merge commit's **tree** equals the tree of the `release/*` head that passed.

    git rev-parse <main-sha>^{tree}  ==  git rev-parse <release-head-sha>^{tree}

A tree hash covers every file, including `.github/workflows/**`, `playwright.config.ts`, every spec, and the lockfiles. Equal tree means equal code, equal specs and equal tests.

## What a reuse is allowed to rely on

All of these must hold, checked by a script in the run itself, from the GitHub API:

1. A CI run with `event = pull_request`, whose `head_sha` has the same tree as the `main` commit.
2. That run's **six** jobs named `Playwright (n/6)` have `conclusion = success` (not skipped, not cancelled), and its Backend and Frontend jobs too.
3. The run finished less than 7 days ago.
4. The head of that pull request is `release/*` (so the browser suite really ran: feature pull requests skip it).
5. Not a `workflow_dispatch` with `force_full=true`.

If any check fails, the full suite runs as today. There is no path in which a missing proof counts as a pass.

## How it plugs into the gate

The production gate (`scripts/ci/ci-is-green.sh`) requires every job whose name contains `Playwright` to have succeeded, so skipped shards would be refused. The shape that keeps the gate honest:

- `ci.yml` gets a `reuse` job on push to `main`: runs the five checks, outputs the matched run id.
- When `reuse` matched, the six shards are skipped and a job named `Playwright (reused from run <id>)` runs only a verification step that re-reads run `<id>` and fails if anything above stopped being true. Its success is the evidence.
- The gate accepts either six successful `Playwright (n/6)` jobs, or one successful `Playwright (reused from run <id>)` job **and no failed shard**. It never accepts a skipped shard on its own.
- Deploy evidence (`scripts/ci/deploy-evidence.sh`) prints the reused run id, so a reader sees that the browser result came from the release pull request.

## Tests that go with it

`DeploymentSourceOfTruthTest` gains: a reuse without a matching tree is refused; a reuse of a run with one skipped or red shard is refused; a reuse older than 7 days is refused; a reuse whose source pull request was not a `release/*` is refused; the gate still refuses a commit with a skipped shard and no reuse job. These use the existing fake-API harness for the gate.

## What it saves and what it does not

On a release, the `main` push stops costing six shards (about 2.5 hours of runner time) and about 20 to 60 minutes of wall time, because the deploy no longer waits for them. It does not shorten the release pull request's own run, and it does not reduce the queue wait for pull requests.

## Risks to name

- A runner image update between the two runs is not re-tested. Accepted: it is the same risk as any two runs hours apart.
- `develop` not containing all of `main` (a hotfix straight to `main`) breaks the tree equality: the check then fails and the full suite runs. That is the safe direction.
- Backend and Frontend could be reused by the same rule; they are cheaper, so they stay as they are until the browser reuse is proven.

## Not proposed

No test is removed, no timeout is raised, no retry changes, and the production gate keeps its rule that browser evidence must exist for the exact commit.
