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

## Not done
- /creatives stays a thumbnail gallery with a fatigue ring; a ring + ranked board does not replace the pictures.
- Content, site and sales-funnel report views as separate views.
- Per-component column and source selection in the registry (only per-component figures and report-level platforms today). No migration needed yet; prefix `2026_12_27_20` reserved.
- Before/after screenshots at 320, 768, dark and LTR (390 and 1440 exist for reports overview and drivers). Chrome was not opened here: the machine is short of memory.
- No Playwright spec was run locally; e2e specs were edited and wait for CI.
