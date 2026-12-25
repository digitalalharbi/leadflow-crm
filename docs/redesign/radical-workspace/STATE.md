# radical-workspace (M4) — resume state

Status words: IMPLEMENTED_NOT_VERIFIED unless stated. Local tsc is OOM-killed (shared 8GB); CI is the type check.

## Merged
- #590 dashboard as one tabbed command board.
- #600 projects, project overview, campaigns, campaign figures, creatives, partners boards.

## Open
- #623 (feat/radical2-workspace-b): dashboard QA fixes (320 overflow, titles on clipped labels, 24px targets); project context strip on every tab; Companies board; campaign feedback loop as outcome cards; campaigns alerts/changes/agents as one board; project lead sources as board cards + ranked ring; Readiness filter chips; tests for companies, partners, context strip, feedback loop, readiness filter. Screenshots (after, 390 and 1440): docs/redesign/workspace/s3after-*.

## Next
- Projects, creatives tests (counts equal list, dash, ellipsis title).
- ProjectDetail tabs not yet rebuilt: files, questions, units, acquisition, automations, activities, reports, integrations.
- Campaigns operations and revenue tabs (OperationsPanel, RevenuePanel).
- Dashboard cards: what happened -> decision logic on the remaining home blocks.
- Before/after pairs at 390 for project detail and campaigns; e2e fixture has no campaigns or creatives (seed them).
- e2e specs not run locally (CI only).
- Account-menu button overflow at 320 is M1's (reported).
