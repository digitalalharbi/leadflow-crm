# Shared development machine: rules for every agent

The machine has 2 CPUs, about 8 GB of memory and one disk shared by all agents. Measured on 2026-12-26: 23 GB free after three old worktrees were removed; 8 GB total memory with about 2.8 GB available while several agents were running.

## Disk

- One worktree per branch, in `/home/claude/wt/<name>`. Remove your worktree when its pull request is merged (the owner or the coordinator removes it; an agent never removes another agent's tree).
- `/tmp/counts-composer-cache` is **never deleted**: Packagist is blocked and every `composer install` depends on it.
- End of every batch: `scripts/dev-clean.sh --db-prefix leadflow_<you>_` (dry run) then `--apply`. It removes only your worktree's browser output (`frontend/e2e/.results`, `.report`, `dist-pwa`, `test-results`), and test databases that carry your own prefix.
- Name every throwaway database `leadflow_<agent>_<purpose>`. A database without that shape is not yours to drop.
- Do not keep videos, traces or screenshots of passing runs. Failed-run evidence goes in the pull request, not in the tree.
- Alert threshold: below 10 GB free, stop starting new browser runs and clean first.

## Memory and CPU

- Heavy work (Vite build, Playwright, vitest runs of many files, `php artisan test` of many files) runs through `scripts/heavy.sh -- <command>`, one command at a time on the machine. It waits at most 300 s for the lock, then gives up and prints who is running (exit 75): do not queue behind it.
- **One small batch per hold.** Three test files at most, or one browser spec file set, per `heavy.sh` call. The lock is released between batches by construction; never wrap a loop of batches, a whole suite or a sweep in one lock. A full backend or frontend suite is CI's job, not the shared machine's.
- A command that has held the lock for more than 10 minutes is wrong for this machine: stop it by its own PID and split it.
- One browser project at a time; the default is `--project=chromium`. Firefox, WebKit and the mobile projects run in CI.
- Your own ports only (one pair per agent), and stop your own servers by PID when the batch ends. Never `pkill` by name.
- Prefer `vite preview` of a build to `vite dev` when a spec run is long: the dev server's memory is what fails first.

## Temporary tests

- A temporary spec or test file lives under `tmp/` in your worktree, is never committed, and is deleted by you at the end of the batch. If it proves something worth keeping, it becomes a real spec in the pull request, with a name that says what it guards.
- Never weaken or delete an existing privacy, permission or isolation assertion to make something pass. Find the root cause, classify it as a product fault or a wrong spec assumption, and report before changing it.

## PHP version

CI runs PHP 8.4. This machine has 8.3.6, and `ppa.launchpadcontent.net`, `packages.sury.org` and the Docker registry are not reachable from the agent network, there is no Docker daemon, and the Ubuntu archive has no 8.4 package. So local PHP cannot be raised without the owner allowing one of those hosts. Until then: creating leads and events fails locally on a readonly-property defect (8.3 only), about nine backend tests fail locally for the same reason, and **CI is the answer** for those. Tests that need a real answer from a lead-creating path are marked in the pull request as "CI decides".
- To unblock: allow one of `ppa.launchpadcontent.net` or `packages.sury.org` in the environment's network settings, then `apt install php8.4-cli php8.4-pgsql php8.4-mbstring php8.4-bcmath php8.4-intl php8.4-zip php8.4-xml php8.4-curl`.

## Clock sweeps

`scripts/clock-sweep.sh` freezes only PHP's clock (`TEST_NOW`); PostgreSQL's `now()` keeps real time. A test whose SQL compares against `now()` can therefore fail in a sweep whose frozen time is hours away from the real time, and pass in CI. Read a sweep failure by checking it at a time close to the real clock (`TEST_NOW=$(date -Iseconds)` passes, `+3 hours` passes) before calling it a defect. A real clock defect is one that fails in CI at the awkward hour, as MyDayTest did at 23:55 Riyadh (#1001).
