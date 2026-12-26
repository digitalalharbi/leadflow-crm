# M7 (links, forms, landing pages): resume state

Branch `feat/radical2-links` (worktree `/home/claude/wt/radical-links`), migration prefix `2026_12_27_70` (none used yet).

## Open / done in this branch (IMPLEMENTED_NOT_VERIFIED, no screenshots yet)
- `GET /tracking/centre` (`LinkCentre`, `LinkCentreTest`): period vs previous, funnel, unknown apart, per-link sparks, channel filter.
- Links centre: `LinksBoard` (FunnelBoard + TrendsBoard + RankedRingBoard + `LinkStateCard` BoardCards), `QuickLink`, pause asked twice, analytics drawer on the same boards with previous-period `previous` counts.
- Forms: `FormsPanel` as state cards with `FormThumb`, `ReadinessStrip` in the builder, `NewFormDialog` chips.

## Next
1. Before/after screenshots at 390 and 1440 (docs/redesign/radical-links/).
2. Per-source drawer (timeline + comparison + period) for origins/attribution tabs; QR centre and health tab on the shared boards.
3. Builder: completion test (test submission with a fake lead, labelled test), desktop/phone preview parity, public `LeadPage` consent/quick-form pass, `DocumentPage`/marketing pages on shared header/footer check.
4. Add any new route to `e2e/fixtures/routes.ts`.

## Phone probe (feat/radical2-links-4)
Probe at 320 and 390 (ar, light): forms, QR, health, /l/<token> and home have no page scroll and no element outside the screen. The links tab had the pills row outside the screen (page did not scroll); fixed by hiding it on phones (`max-sm:hidden`, the numbers are in the row sheet). The links-tab after-shot and a 768/1440 matrix were not retaken: IMPLEMENTED_NOT_VERIFIED.
