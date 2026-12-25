# radical-integrations (M3) — resume log

Branch `feat/radical2-integrations`. Status words per CLAUDE.md; nothing here is LIVE_VERIFIED.

## Open
- Slice 1: integrations command centre + data-quality board (IMPLEMENTED_NOT_VERIFIED: no browser pass yet, screenshots pending).

## Built in slice 1
- `pages/Integrations.tsx`: header (ready / connected / last success / received / attention), channel card grid,
  attribution board, feedback view; drawers for channel, connect wizard, failures, sync log, intake.
- Classified failures: backend `category` + `summary`; proof of isolation `IntegrationHubTest::test_the_header_summary_counts_one_workspace_only`.
- `pages/DataQuality.tsx` on BoardCard / StateFlowCard.

## Not done / next
- Before/after screenshots at 390 and 1440.
- Project-scoped hub (hub is workspace-level); linked accounts per card; opportunity stage in the attribution chain.
- More vitest: FailuresDrawer, AttributionBoard, ConnectWizard, SyncLog.
