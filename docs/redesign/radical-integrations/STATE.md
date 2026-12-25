# radical-integrations (M3) — resume log

Branch `feat/radical2-integrations`. Status words per CLAUDE.md; nothing here is LIVE_VERIFIED.

## Open
- #603 slice 1: command centre + data-quality board.
- Slice 2 (same branch, pushed after #603): tests for FailuresDrawer, AttributionBoard, ConnectWizard, SyncLog; linked accounts and capability marks on each card; opportunity/won stages in the attribution chain (`stages` in `/tracking/attribution/coverage`); project chips scoping the attribution board and the wizard.

## Merged / open
- #603 merged (slice 1). #620 (`feat/radical2-integrations-2`): slice 2 + honest reasons + project-scoped intake; Backend and Frontend CI green on 1d91233b.
- Phone header: five tiles in two columns, last one full width (this commit).

## Screenshots
`after-*.png` (390 and 1440: integrations, attribution tab, data-quality) were taken from a static `vite build` + `vite preview` against the e2e seed (`/tmp/radint_shots.sh`). `before-*.png` need a build of the parent of #603's merge (`fffdf7b7`); the first attempt was OOM-killed (rc=137), a retry is queued behind `/tmp/heavy.lock`. Until `before-*.png` exist here, the visual diff is not proven.

## Not done / next
- Nothing tried against a real platform.
- Per-platform reasons cover only what the hub tracks (app not registered, grant ended, re-approval, expiring, retry wait, paused); no scope-missing reason is tracked, so none is shown.

## Local gotcha
The shared vendor copy's composer autoload can point at another agent's tree; fix the `$baseDir` lines in `vendor/composer/autoload_*.php` of your own copy before running PHPUnit. A `vite preview` started inside a flock job keeps the lock alive: kill it by pid.

## 2026-12-25 update (slice 3)
- Merged: #603 (5940a372), #620 (1d91233b). Open: #642 (`feat/radical2-integrations-3`).
- Screenshots: 390 and 1440 before/after; 320 dark RTL and 768 dark LTR after (no horizontal overflow, scrollWidth delta 0).
- 768 header showed an empty cell after the fifth tile; CommandHeader now uses flex-wrap with grow so rows fill. The 768 shots predate that fix and need a re-shoot.
- Named limitation: the server tracks no OAuth scopes, so a "missing permission" reason is not shown (it would be invented). Needs scope tracking on the connection first.
