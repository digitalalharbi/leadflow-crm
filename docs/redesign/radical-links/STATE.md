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


## 2026-12-25 — #730 follow-up

- Public routes inventory (App.tsx): `/`, `/features`, `/journey`, `/vision`, `/privacy`, `/terms`, `/data-deletion`, `/security`, `/insights(/:slug)`, `/pricing`, `/signup`, `/contact`, `/about` use the shared marketing header and footer (`pages/public/Marketing.tsx`, pinned by `publicChrome.test.ts`). `/p/:token`, `/l/:token` (PublicLeadPage), `/r/:token` and `/reports/share/:token` are deliberately chrome-free: they are the customer's own page or a client's report, branded by the workspace, not by Mohtam. Not changed.
- Phone row: secondary link actions live in the row's DetailSheet below `sm` (`sheet-qr-<token>`); `partners-qr.spec.ts` follows that path.
- Chip counts: develop's `states.attention` server count intentionally exceeds loaded rows; not forced equal to the page.
- Next: attribution, destinations, QR and health tabs onto CompactRow; DetailSheet for forms; after-screenshots once at the end.

## M7 round 5 (feat/radical2-links-5)
- AttributionPanel: the five questions and the ranking are CompactRows; a ranking row opens a DetailSheet (testids `attribution-detail`, `rank-<key>`). Ring, donut and the model grid stay. Compare chips wrap; HeatGrid no longer forces 288px (it overflowed at 320).
- Probe (links, attribution, /p, /r, /reports/share at 320/390/768/1440): no page scroll, nothing off-screen. /p /r /reports/share were probed with a made-up token, so this is the not-found state, not a real page. Shots: `after2-*`.
- e2e: step 6 added to tracking-hub journey (attribution row sheet, lead in the leads list). Not passing locally: PHP 8.3 cannot unserialize LeadCreated, so the form submit fails here; CI on PHP 8.4 judges. IMPLEMENTED_NOT_VERIFIED.
- Dedup with reports: reports' AttributionSection is a client-facing slice with its own data; the Tracking Health tab (link health) and Integrations ConversionHealthPanel (platform feedback) answer different questions. No code removed.
- Isolation test: FormToReportJourneyTest::test_another_workspace_sees_none_of_it, tracking-hub-isolation.spec.ts.
