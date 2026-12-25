# radical-workspace (M4) — resume state

Status words: IMPLEMENTED_NOT_VERIFIED unless stated. Local tsc is OOM-killed (shared 8GB); CI is the type check.

## Merged
- #590 dashboard as one tabbed command board.
- #600 projects, project overview, campaigns, campaign figures, creatives, partners boards.

## Merged (continued)
- #623 dashboard QA, project context strip, Companies, feedback loop, sources, Readiness chips.

## Open
- #625 (feat/radical2-workspace-c): ProjectDetail tabs (units, files, questions, acquisition, leads, campaigns/platforms ranking, automations, integrations) as BoardCards; Campaigns Operations and Revenue tabs as cards plus ranking (status filter is chips); Partners cards; anomaly cards on the dashboard (what happened -> decision); labelled sample campaigns and creatives via `leadflow:seed-e2e --with-campaigns` (opt-in, base fixture counts unchanged). Tests: Projects, ProjectWorkspace, Creatives, CampaignPanels, InsightCards, Partners. Screenshots: docs/redesign/workspace/after-* and before-* (390 and 1440).

- #632 (feat/radical2-workspace-d, base develop): NowBoard and recommendations on BoardCard.
- #633 (feat/radical2-workspace-e, stacked on #625): project activity and reports tabs, ad verdict cards, KpiCard value no longer overflows at 320. Dark + English LTR shots at 320/390/768/1440: docs/redesign/workspace/dark-*. Only remaining 320 overflow is the header account-menu (M1).

## Next
- Dashboard: insight fact cards (after #625 merges, same file as the anomaly cards).
- Sources and content have no route of their own: project sources (#623) and Creatives (#600/#625) are those pages.
- Before shots of the old Operations tab crash the headless browser (large table), so that pair is incomplete.
- Partners screenshots need partner rows in the fixture (none seeded).
- e2e specs not run locally (CI only).
- Account-menu button overflow at 320 is M1's (reported).

## 2026-12-25 — slice e (#633), status IMPLEMENTED_NOT_VERIFIED

#625 and #632 are merged into develop. #633 adds: project activity and reports tabs as BoardCards, ad verdict row on AdCard,
InsightCards facts as "what happened -> decision" BoardCards, page comparison as a ranked ring board, NowBoard cards filling
their row (`w-full`), KpiCard value truncation, and the onboarding checklist no longer overflowing at 390 (steps container
`basis-full`, label truncates). Dark LTR home shots at 320/390/768/1440 and ops/creatives/revenue shots are in
`docs/redesign/workspace/dark-*.png`; no horizontal scroll at any width on /dashboard.
Not done: project "development" tab, Readiness 768/1440 shots, partners shot (no partner rows in fixture), Revenue inner chip groups still custom buttons.
Header 320 overflow is M1's (#641).

## 2026-12-25 (later) — slice e, second pass, IMPLEMENTED_NOT_VERIFIED

- Project "development" tab: pull requests and deployments are BoardCards (`pull-requests`, `pr-<n>`, `pr-<n>-readiness`,
  `deployment-<env>`; state in the what-box, next move in the decision box via new `development.next.*` and
  `development.deployNext.*`). Proof: `src/pages/ProjectDevelopment.test.tsx`. No screenshot: the e2e fixture has no linked
  repository, so the tab shows its link-a-repository state.
- Revenue TrendCard and RankingCard chip groups are `OptionChips` (ids `trend-<key>`, `ranking-<key>` unchanged).
- CompanyDetail: no workspace route exists (only `/platform/companies/:id`, M1's); Companies is already cards.
- Shots: `dark-readiness-768/1440`, `final-ops-390/1440`, `final-revenue-390/1440` (dark, LTR), no horizontal scroll.
- /dashboard at 320 after #641: NOT re-checked, #641 is still open (BLOCKED on that merge). The 320 shot taken before it has no overflow.

## 2026-12-25 — slice f (feat/radical2-workspace-f), IMPLEMENTED_NOT_VERIFIED

- #633 merged into develop (CI Backend and Frontend green on 432c7d7f).
- Seed: the base fixture already has the linked repository (`acme/portal`), pull requests and deployments, so the development tab
  needs nothing new. `leadflow:seed-e2e --with-workspace` adds three labelled "تجريبي" partners (refused in production like the
  rest of `seed-e2e`). Proof: `E2EWorkspaceSeederTest` (alpha tenant gets them, beta tenant none, second run adds nothing).
- Shots (dark, LTR, no horizontal scroll): `f-pj-dev-320/390/768/1440` (development tab on cards), `f-partners-390/1440`,
  `f-home-320/390` (/dashboard at 320 and 390 on develop WITHOUT #641, which is still open; re-check after it merges).
- Operations "before": not possible, the old table crashes the automated Chrome; recorded in matrix-evidence.json.
- CompanyDetail: no workspace route; `/platform/companies/:id` belongs to M1/M2 and is listed for them.
- matrix-evidence.json now has rows for /dashboard, /readiness, /projects, /projects/:id, /companies, /campaigns, /campaigns/:id,
  /creatives and /partners.

## 2026-12-25 — slice f, second pass

- Backend failure on #644 (68 tests): my `E2EWorkspaceSeederTest` had no `RefreshDatabase`, so its seed stayed in the shared test
  database and later tests saw leaked rows. Fixed with the trait (fe6fda66); proven by running the test alone in a scratch database
  (`tenants` count 0 before and after). Other failures seen locally (14 in ExternalFormKeysTest/LeadManagementTest on PHP 8.3) are
  identical with and without this test.
- `seed-e2e --with-workspace` also seeds the labelled sample campaigns (isolation asserted in the same test).
- Shots (dark, LTR, no horizontal scroll): every project tab `t-tab-*` and `t-campaign-detail` at 320/390/768/1440.
  `/campaigns/:id` overflowed at 320/390 (actions row); fixed with `flex-wrap`.
- Router inventory vs §9: matrix-evidence.json now has a row for every workspace route. Mine are filled; the others carry
  an `owner` and `handover` field naming the lane that must fill them.
- /dashboard re-checked after #641 merged (develop merged into this branch): 320 and 390, dark LTR, no horizontal scroll
  (`f2-home-320/390.png`).

## 2026-12-25 — slice f, Arabic RTL pass

- Arabic RTL, light and dark, no horizontal scroll: 9 screens at 320/390/768/1440 and the 12 project tabs at 390/1440
  (`ar-light-*`, `ar-dark-*`, 120 shots).
- States: `M4States.test.tsx` covers loading, empty, error and a nine-digit figure for partners, projects and companies
  (long names are in each page's own test).
- "التعاقدات": no such route or screen exists in the router or the spec; "عقد" is only a file category in the project files tab.
- CI on #644 head 7083954: Backend and Frontend green, E2E skipped (feature PR into develop).

## 2026-12-25 — legacy-data tests and Arabic phone shots (IMPLEMENTED_NOT_VERIFIED)

- Legacy-data tests (old rows, empty fields, long names, huge numbers, empty tabs): `LegacyWorkspace.test.tsx`, `LegacyProjectTabs.test.tsx` (units, files, questions), `LegacyCampaigns.test.tsx` (campaigns, creatives). Files tab empty is now an EmptyState.
- Arabic RTL light and dark shots at 320 and 768 for all 12 project tabs: `docs/redesign/workspace/ar-*-tab-*-{320,768}.png`, no page overflow.
- Small fixes from the M10 sweep: `title` on readiness item and blocker spans and the session user agent; OptionChips chips are at least 28px tall (the /settings tabs).
- Blocker: Nasl and Rawaq are not reachable from the current inspection account; nothing was read, written or seeded there. Legacy-data tests stand in until a live check is possible.

## 2026-12-25 — §9 projects row: team and visits tabs (IMPLEMENTED_NOT_VERIFIED)

- Spec row "Projects / ProjectDetail" names sources, clients, opportunities, automation, links, reports, team, visits and settings. Built: all but settings. New: `team` and `visits` tabs (`ProjectVisitsTeam.tsx`), `project_id` filter on `GET /appointments`, `team` loaded on `GET /projects/{id}`. Tenant isolation proof: `ProjectVisitsAndTeamTest` (another workspace's project id matches no visit).
- Open row: project settings tab. Named blocker: project edit lives in the /projects form; what a settings tab should hold is a product decision.
- Open row: workspace `/companies/:id` does not exist (platform route belongs to M1/M2).
- Shared fixes: BoardCard open-title and OptionChips chips reach the target size (/settings tab cards 21px to 28px, 12 undersized targets down to 1 at 390).

- Project settings tab built on the shared `ProjectEditor` (the /projects drawer uses the same component). No goal field exists in the project data model; none was invented.
- Dashboard row "work stock apart from the period": `GET /dashboard/command` takes no period; pinned by `CommandCenterTest::test_the_work_stock_does_not_follow_the_period_filter`.
- BoardCard 28px open-title: 390 shots of /projects, /partners, /automation, project settings show no overflow; /automation still has 4 undersized targets (automation lane).
