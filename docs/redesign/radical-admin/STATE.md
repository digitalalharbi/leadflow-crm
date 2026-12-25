# radical-admin (M2) — resume state

Updated 2026-12-25. Nothing here is LIVE_VERIFIED.

## Merged
- #588 platform console as routed boards, connection state kit (merged into develop).

## Open
- #594 `feat/radical2-admin-2`: service centre, usage and AI quotas, filterable audit, app cards with drawer.
- slice 3 `feat/radical2-admin-3`: plans cards + 4-step confirm sheet, access cards, security card, queue pills, platform health (`GET /super-admin/service-health`), tests (`PlatformControlBoards.test.tsx`, `ServiceHealthBoardTest`), `MATRIX-platform.md`.

## Screenshots
Tried 2026-12-25: backend seeded (leadflow:seed-e2e + e2e platform owner), vite dev and system chrome. The tab crashed or timed out on this 2-CPU, 8 GB machine shared by ~15 agents (vite dev compile; the production build waited behind 26 jobs on /tmp/heavy.lock). No picture was taken, so every route in MATRIX-platform.md stays IMPLEMENTED_NOT_VERIFIED visually. Script: /tmp/radadmin_shot.mjs (token via /platform/auth/login, external hosts blocked).

## Resume
- #599 merged. #607 (slice 4: support sessions, access-removal confirm, plans/access/support tests, settings confirm) open, branch `feat/radical2-admin-4`.
- Screenshots: `tools/shots-run.sh` (copy to /tmp, run under `flock /tmp/heavy.lock` with `CHROME=/opt/pw-browsers/chromium_headless_shell-1243/chrome-headless-shell-linux64/chrome-headless-shell`; it needs a `radical-admin-before` worktree at ea26db76 and unique ports 18731/15731/15732). A first attempt waited more than 2 hours in the lock queue (28 jobs). An earlier run took `before` shots from another agent's vite on 5132 (port in use), so they were discarded.

## Next
1. StateFlowCard now wraps BoardCard (done by M1 in #606); new state cards use BoardCard directly.
2. Before/after screenshots at 390 and 1440 for every route in MATRIX-platform.md.
3. (settings are cards with a confirm sheet; done) support sessions, platform login/access pages, confirm step for access change.
4. Dedicated PlansManager and access matrix tests.

## Tenant isolation proofs
- PlatformUsageAndAuditBoardTest::test_a_company_user_gets_404_on_the_usage_board_and_the_trail
- ServiceHealthBoardTest::test_a_company_user_gets_404_on_the_service_health_board
- Cheap company id source for sweeps: GET /api/v1/super-admin/tenants (owner only).

## Screenshots (taken 2026-12-25)
`before-*.png` (develop at ea26db76) and `after-*.png` (this branch) at 390 and 1440 for /platform, services, usage, audit, apps, plans, settings, security, queues, support. Seeded e2e data (labelled fixtures). Page overflow check: no sideways scroll on any. Dev vite and system headless Chromium; one early run was discarded because port 5132 belonged to another agent's server. Not shown: company page (needs an id), plan edit sheet, quota sheet, confirm sheets (no interaction shots).

## Slice 5 (PR #640) — screenshot coverage and BoardGrid fill
- After-only variants for the ten routes: 320, 768, dark 390, LTR 390 (tools/shots2.mjs, shots2-run.sh); company page at 1440 and 390; plan edit sheet and settings save-confirm sheet at 1440. No page-level sideways scroll in any shot (usage-768 and audit-768 crashed once under memory pressure, retried).
- Interaction shots: support end-session confirm (the script starts a demo support session, reason marked as a test, through the API), module-removal confirm on a company with several people, company page folded and with the access fold open.
- Company page: who-reaches-what and invoices fold (Fold), access cards show only the roles that reach each module, add-ons and modules are chips. The page is about 1800px tall instead of 4300px.
- `BoardGrid fill` (wrap and grow) is used by the service grid and the access matrix so a short last row leaves no blank cell.
- Status: IMPLEMENTED_NOT_VERIFIED. Playwright not run locally; E2E does not run on feature PRs.
