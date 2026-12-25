# radical-integrations (M3) — resume log

Branch `feat/radical2-integrations`. Status words per CLAUDE.md; nothing here is LIVE_VERIFIED.

## Open
- #603 slice 1: command centre + data-quality board.
- Slice 2 (same branch, pushed after #603): tests for FailuresDrawer, AttributionBoard, ConnectWizard, SyncLog; linked accounts and capability marks on each card; opportunity/won stages in the attribution chain (`stages` in `/tracking/attribution/coverage`); project chips scoping the attribution board and the wizard.

## Not done / next
- Before/after screenshots at 390 and 1440: the local Chromium renders only with --single-process, and the dev server is OOM-killed under shared memory pressure, so no real screenshot exists. Capture in CI or on a quieter machine (`/tmp/radint_shots.mjs` idea: API on 8123 with e2e seed, admin@e2e.test).
- The hub's own channel list is workspace-level; only attribution and the wizard follow the project chip.
- Honest per-channel reason for not being able to connect: today the awaiting card states only "app not registered"; the reason strings per platform are not separated further.
- Nothing tried against a real platform.

## Local gotcha
The shared vendor copy's composer autoload can point at another agent's tree (`radical2-qa`); fix the `$baseDir` lines in `vendor/composer/autoload_*.php` of your own copy before running PHPUnit, or tests run another tree's code.
