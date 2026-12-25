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
