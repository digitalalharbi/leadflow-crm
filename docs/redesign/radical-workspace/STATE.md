# radical-workspace (M4) — resume state

Status words: IMPLEMENTED_NOT_VERIFIED unless stated. Local tsc is OOM-killed (shared 8GB); CI is the type check.

## Merged
- #590 dashboard as one tabbed command board.
- #600 projects, project overview, campaigns, campaign figures, creatives, partners boards.

## Merged (continued)
- #623 dashboard QA, project context strip, Companies, feedback loop, sources, Readiness chips.

## Open
- #625 (feat/radical2-workspace-c): ProjectDetail tabs (units, files, questions, acquisition, leads, campaigns/platforms ranking, automations, integrations) as BoardCards; Campaigns Operations and Revenue tabs as cards plus ranking (status filter is chips); Partners cards; anomaly cards on the dashboard (what happened -> decision); labelled sample campaigns and creatives via `leadflow:seed-e2e --with-campaigns` (opt-in, base fixture counts unchanged). Tests: Projects, ProjectWorkspace, Creatives, CampaignPanels, InsightCards, Partners. Screenshots: docs/redesign/workspace/after-* and before-* (390 and 1440).

## Next
- Dashboard: the other home blocks (insight fact cards, recommendations) onto the what -> decision card.
- ProjectDetail activities and reports tabs.
- Campaign detail lower sections; sources and content pages.
- Before shots of the old Operations tab crash the headless browser (large table), so that pair is incomplete.
- Partners screenshots need partner rows in the fixture (none seeded).
- e2e specs not run locally (CI only).
- Account-menu button overflow at 320 is M1's (reported).
