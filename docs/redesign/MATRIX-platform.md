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

## Section 3A of MOHTAM_RADICAL_PRODUCT_DESIGN.md, line by line (owner console)

| Spec line | Built | Open |
|---|---|---|
| Service readiness: ready / blocked / degraded, linked companies, last failure and its impact, fix links; ad apps, AI, mail, system alerts, WhatsApp/WSLA, queues, webhooks | ServiceCentre cards worst first with state ribbon and fix link (#594); queues board (#599) | webhook signals and platform sending status are not on the same board; last-failure impact is a class, not a sentence |
| App catalogue as cards with a drawer: fixed logo, state, official permissions, last check, workspace count, activation path; drawer with readable ids, write-only secrets, copyable callback, checklist, rotation, audit | PlatformApps cards and drawer (#594) | re-read in code: drawer has the checklist with verify chips, copyable callback addresses (CopyRow), write-only keys, the rotation record (`app-rotations`) and the last error; `PlatformApps.test.tsx` covers each. Not re-seen on screen in this pass |
| Service health: sync time, token expiry, error rate, queue size, rejected-signature signals, platform sending status; test separate from real | ServiceHealthController: live vs sandbox counts, last sync, error rate, failure class (sign-in, rate, network, other) (#599) | token expiry is the soonest `expires_at` found in stored connection credentials (only that date is read); a connection that records none shows a dash, and most ad connections do not record one yet. Rejected-signature count (7 days, dash when no webhook arrived) and platform sending state (ok, struggling, mail sign-in failing, dash when nothing was sent) are on the health row. Queue size stays on the queues board |
| Consumption and plans: AI limit and real use, calls or tokens versus spend, company quotas, access rules; owner-editable with audit and confirm | UsageBoard ring and ranking by calls or tokens, plan quota sheet with confirm (#594), plans sheet (#599), access matrix (#599) | calls, tokens and the platform cap sit in one group; the spend limit is its own group with a dash and a tooltip, because the platform stores no spend limit (it is set at the provider) |
| Organisations, plans, access, filterable audit, no tenant leakage | OrganizationsBoard, company page with folds (#588, #643, #651), audit chips and search (#594); EnsureSuperAdmin answers 404 to a company user | none known |

Screenshots at 320, 390 and 768 (Arabic, light) exist for all eleven sections and the company page.

E2E diagnosis (no CI log was available: the E2E job of run 51721415230 was still running and run logs were not downloadable). Locally, platform-console "each tenant shows its subscription" failed twice on the card `tenant-row-e2e-alpha` not appearing within 10 s while the beta card and the search specs passed; saas had three failures not analysed. The board endpoint returns every tenant ordered by name, so a missing card is more likely a slow first load on a busy machine than a code defect, but that is not proven. Next step: read the finished E2E job of that run for these two specs.
