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

| Sales funnel view | `sales_funnel` section: FunnelBoard stages + ranked lost reasons from one cohort; tab "قمع المبيعات" under Sales; live link, saved report, preview; `reasons` figure selectable, server drops reasons and cost when not chosen (`ReportSalesFunnelTest`, incl. company B) | this slice |
| Figure selection per component | each component's `metrics` are its columns/figures; `loss_reasons` now has `count`/`share`, narrowed on the server | this slice |
| Funnels on the shared board | PipelineHero, manager view, RevenuePanel, AutomationBoard use `FunnelBoard`; `pipeline.spec.ts` reads `data-count` on `funnel-stage-*` | this slice |
| 320px header | shell header overflowed 1px at 320 on every page; fixed in `Topbar.tsx` | this slice |

## Not done
- Screenshots: after-* for the sales funnel tab, /campaigns and /pipeline at 320, 390 (light and dark), 768, 1440 and 1440 LTR, all with no page-level horizontal scroll. /creatives and content/site have none: the e2e fixture has no ads or tracking links, so those boards show their empty state; no before-shots.
- Columns per table: the figures per component are the columns; no separate per-column order/visibility beyond that.
- Playwright was not run locally. The develop E2E run 51698410412 (head f4e9c3fb) was still running when this was written; the pipeline.spec.ts edit is unverified.
