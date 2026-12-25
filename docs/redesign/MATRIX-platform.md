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

## §9 delivery card (spec section 9), platform routes

All routes are for the platform owner (`EnsureSuperAdmin`; a company user gets 404). Shots live in `docs/redesign/radical-admin/`: `before-<route>-{390,1440}.png`, `after-<route>-{390,1440}.png`; extra after-only `-320`, `-768`, `-dark390`, `-ltr390`. Shared components: BoardCard, BoardGrid (`fill`), MetricPill, Sheet, FilterChips, EmptyState, Fold. Live evidence: none for any row (no production session), so none is LIVE_VERIFIED.

| Route | PR + SHA | Interaction | Sizes / language / mode | CI | Gaps |
|---|---|---|---|---|---|
| /platform (companies) | #588 101fb055, #640 f0efae06 | company cards open the company page | 320, 390, 768, 1440; RTL, LTR, dark | Backend, Frontend green on #640; E2E not run on PRs | none known |
| /platform/companies/:id | #588, #599 f4b3fe21, #607 3d69a28f, #643 (open) | folds: who-reaches-what, invoices; add-ons and modules as chips; module removal asks first | 320, 390, 768, 1440, dark 390, LTR 390 (after-company-*, after-company-access-1440, after-sheet-module-remove-1440) | #643 | extra-seats and seat-override are still plain number fields; limits are chips (plan or custom) |
| /platform/services | #594 782fa64f | worst-first cards, fix links | all variants | green | token expiry not tracked |
| /platform/usage | #594 | quota sheet, 3 steps | all variants | green | none known |
| /platform/audit | #594 | kind and period chips, search, diff | all variants | green | none known |
| /platform/apps | #594 | card to drawer | all variants | green | no real platform app registered |
| /platform/plans | #599 | 4-step plan sheet with confirm | all variants, plan edit sheet shot | green | none known |
| /platform/settings | #599, #607 | save asks to confirm listing the changes | all variants, confirm sheet shot | green | none known |
| /platform/security | #599 | 2FA card | all variants | green | none known |
| /platform/queues | #599 | metric pills | all variants | green | none known |
| /platform/support | #607, #640 | live/ended chips, end-session confirm | all variants, confirm sheet shot (the shot script starts a demo support session through the API) | green | the e2e seed itself has no live session |
| /platform/business | #588 | ring boards, alert cards | before and after at 390 and 1440, after at 320, 768, dark, LTR | green | ring centre label is clipped to "…" at narrow widths (full text on hover); the header action "عميل جديد" repeats on every platform section |

E2E: the last finished End-to-end run (main, 51672814865, before this work) had no failing platform spec; its failures were `campaigns.spec.ts:48`, `connect-sources.spec.ts`, `cross/critical.spec.ts` and the workspace `route-sweep` specs (not this lane). Specs that drive platform screens (`saas.spec.ts` support entry, `platform-console.spec.ts` entitlements form, `tenant-onboarding.spec.ts`) use test ids that are unchanged.

Playwright for the platform specs was not run locally: free memory stayed near 2 GB with other agents running, so the browser suite is left to CI (it does not run on feature PRs, only on develop, release PRs and main).
