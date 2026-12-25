# Reports lane (M8) — state

Status words: IMPLEMENTED_NOT_VERIFIED unless a check is named. Nothing here is LIVE_VERIFIED.

## Done (merged or in a PR)
| Surface | What | PR |
| --- | --- | --- |
| /reports overview | one card: funnel board + trends board + quality bar | #586 (merged) |
| Shared report page | no category tab bar; slides one press away; previous-period chip | #586 |
| /reports views | 13 tabs become 7 question groups with sub-chips | #604 |
| Drivers, weekly, team intelligence | ring + ranked board / trends board | #604 |
| Registry server-side test | money hidden when off, unchosen figure absent, tenant isolation (`ReportRegistryServerSideTest`) | #604 |
| /dashboard | already on `HomeBoard` / `AnalyticsBoard` / `DashboardFunnel` (earlier rebuild) | develop |
| /campaigns overview | marks + `FunnelBoard` (platform marks narrow the ranking) + `RankedRingBoard` | this slice |
| /campaigns/:id | funnel on `FunnelBoard` | this slice |
| /tracking links centre | one board (funnel, period comparison, ranked ring), built by the links lane | develop (f68dbc9f) |
| /creatives | `RankedRingBoard` (qualified, leads, won, CTR, fatigue, spend) above the picture grid | this slice |
| Content and site report views | `content` (ads) and `site` (links) sections in the registry, live link, saved report, draft preview and internal tabs; money figures server-side only; tenant isolation test | this slice |
| Per-component sources | `options.platforms` per component, chips in the Share tab, narrowed on the server | this slice |

## Not done
- Sales funnel as its own view: it already exists as the `funnel`, `sales_intel`, `sales_breakdown` and `loss_reasons` sections; no separate view was built.
- Per-component column selection (figures and sources exist).
- Before/after screenshots at 320, 768, dark and LTR: NOT taken. The local Vite server was OOM-killed twice (shared machine, load above 9) and the saved PNGs were connection-error pages, so they were deleted, not committed. Status: IMPLEMENTED_NOT_VERIFIED visually.
- No Playwright spec was run locally; the develop E2E run for #604 was cancelled by a newer push, so the edited specs await the run on the current develop head.
