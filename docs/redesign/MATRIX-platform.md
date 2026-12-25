# M2 — owner console: route matrix

Status words: IMPLEMENTED_NOT_VERIFIED (written and unit tested, no before/after screenshots, not seen on production). Nothing here is LIVE_VERIFIED.

| Route | What it is now | Proving tests | Tenant isolation | State |
|---|---|---|---|---|
| /platform (companies) | Company board, company as a page at /platform/companies/:id with suspension and support entry as decision cards | PlatformBoards.test.tsx | EnsureSuperAdmin answers 404 to a company user | IMPLEMENTED_NOT_VERIFIED |
| /platform/business | Pills, two ranked ring boards (states, plans), alert cards | PlatformBoards.test.tsx | same | IMPLEMENTED_NOT_VERIFIED |
| /platform/services | Service centre: worst-first cards, state ribbon, fix link; per-platform health (live vs sandbox, last sync, error rate, failure class) | PlatformControlBoards.test.tsx, ServiceHealthBoardTest | ServiceHealthBoardTest::test_a_company_user_gets_404_on_the_service_health_board | IMPLEMENTED_NOT_VERIFIED; token expiry is not tracked, so it is not shown |
| /platform/usage | AI use per company, plan quotas, near/over cards, 3-step quota sheet saved through the audited settings route | PlatformControlBoards.test.tsx, PlatformUsageAndAuditBoardTest | PlatformUsageAndAuditBoardTest::test_a_company_user_gets_404_on_the_usage_board_and_the_trail | IMPLEMENTED_NOT_VERIFIED |
| /platform/audit | Kind and period chips with counts, search, expandable name/value diff, secrets masked | PlatformControlBoards.test.tsx (flattenChanges), PlatformUsageAndAuditBoardTest | same | IMPLEMENTED_NOT_VERIFIED |
| /platform/apps | App catalogue as cards, one drawer per app | PlatformApps.test.tsx | PlatformOAuthAppsTest | IMPLEMENTED_NOT_VERIFIED |
| /platform/plans | Plan cards (BoardCard), edit as a 4-step sheet ending in a confirmation that names how many companies are affected | PlatformControlBoards.test.tsx | PlanController is owner-only | IMPLEMENTED_NOT_VERIFIED |
| /platform/security | Second factor as a decision card | none new | platform auth | IMPLEMENTED_NOT_VERIFIED |
| company access matrix | One card per module, role chips, role filter | PlatformControlBoards.test.tsx | access-matrix route is owner-only | IMPLEMENTED_NOT_VERIFIED |
| /platform/support | Support sessions as cards, live/ended chips, ending one takes a confirming sheet | PlatformControlBoards.test.tsx | ImpersonationController owner-only | IMPLEMENTED_NOT_VERIFIED |
| company page, person modules | Taking a module from a person asks first (sheet), giving it back does not | PlatformBoards.test.tsx | owner-only access route | IMPLEMENTED_NOT_VERIFIED |
| /platform/settings | Setting cards, save opens a confirm sheet listing the changes (secrets masked) | PlatformSettings.test.tsx, WslaSettings.test.tsx | settings route owner-only | IMPLEMENTED_NOT_VERIFIED |
| /platform/queues | Pills instead of three cards; board unchanged | QueueBoard.test.tsx | owner-only | IMPLEMENTED_NOT_VERIFIED |

Not done: Playwright; platform login page is already its own door with a code step (not changed); no separate platform "access" page was built (company access lives in the company page and the matrix).

## Slice 5 addendum
Screenshots: 10 routes x {390, 1440} before/after, plus after-only 320, 768, dark and LTR, the company page and two sheets (`docs/redesign/radical-admin/`). Service grid and access matrix fill their last row (`BoardGrid fill`). Still open: support end-session confirm shot, module-removal confirm shot, platform Playwright specs read from CI.
