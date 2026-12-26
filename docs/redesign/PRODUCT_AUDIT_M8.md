# M8 product audit: analytics, reports, shared links (BI)

Scope: section 9 of `MOHTAM_FULL_TRANSFORMATION.md`. Method: code read from screen to server, `LeadCounters` and `LeadFunnel` as the references. Status words follow `CLAUDE.md`. Nothing here was read from a real workspace.

## Definition consistency (first finding set)

| # | Figure | Where it disagreed | Status |
|---|---|---|---|
| 1 | Creative "qualified" | `CreativePerformance` counted `qualification_status = qualified or status in (...)` and left out the interested step; the funnel (`LeadFunnel::stages()['qualified']`) includes it. An ad row could show fewer qualified leads than the funnel over the same leads. | Fixed here: the row uses `LeadFunnel::aggregateSelect`. Test `DefinitionsAgreeTest` (fails without the fix). |
| 2 | "Needs a person" in the live report (automation and executive automation sections) | `LiveReport` counted `needs_human_reason is not null and status not in (won, lost)`. `LeadCounters` says open, handed off and nobody acted since. A stale reason on a lead automation later took back was counted, and the figure did not equal the list. | Fixed here: both places call `LeadCounters::apply(..., 'needs_human')`. Same test, against `/leads?view=needs_human`, with another workspace's lead present. |
| 3 | "Replied" | `LeadFunnel::full()` counts a reply by first response OR a later stage; `LeadFunnel::aggregates()` counts first response only. Two meanings under one word depending on the screen (funnel vs grouped rows). | Open, P1. Needs a naming decision (replied vs reached-a-reply stage) and a migration of tests; not changed blind. |
| 4 | "Engaged" | Identical literal SQL in `ManagerCenter`, `QualityBreakdown` and the `replied` column of `LeadFunnel::full()`. Same result today, three copies. | Open, P2: move to one `LeadFunnel::stages()['engaged']`. |
| 5 | Revenue | `SourceAttribution`, `OperationsHome`, `QualityBreakdown` and `LiveReport` each sum `deal_value_minor` for won leads with their own filter. Same predicate now, no shared helper. | Open, P2. |

## Capability status (from the code, not from a live workspace)

| Area | Real from UI to server? | Gap | Priority |
|---|---|---|---|
| Executive analytics (home, manager centre, decision boards) | Yes, `LeadCounters` based; card equals list is tested for decision inventory and attribution rows | Period is not carried into some inventory cards (work inventory ignores the period chip by design; it is not said on the card) | P1 |
| Marketing and sales funnel, sales funnel view, loss reasons | Yes, registered report views | Replied meaning (#3) | P1 |
| Rep performance, contact speed | Yes (`RepPerformance`, `ContactCoverage`) | Response time never ranked on purpose; no target per rep | P2 |
| Source and campaign quality | Yes (`QualityBreakdown`, `SourceAttribution`) | Revenue helper (#5) | P2 |
| Periods, trends, comparison | Yes; compare toggle, earlier period, dash for no data | Forecast only when pipeline data exists (`PipelineForecast`); no seasonality | P3 |
| Custom, saved and shared reports | Yes: one builder for live link, saved report, draft preview; hide enforced on the server | Components registered in the settings registry: complete for the new sections; no scheduled-email attachment | P2 |
| Alerts on unusual change | `AnomalyDetector`, `Baseline`, `AnomalySettings` exist | Not shown on the report screens as "what changed, why, what to do" in one place | P1, next |
| "What changed, why, what to do" | Conclusions strip (insights and recommendations) on every report tab | Only findings the engine already produces; no per-metric driver breakdown | P1, next |

## Order of work

1. Definitions (#1, #2 done in this PR; #3, #4, #5 next, one PR, with tests proving screen = list).
2. Anomaly alerts surfaced beside the metric they concern (depends on 1, `InsightEngine`).
3. Driver breakdown for a metric that moved (depends on 1).

Nothing here is `LIVE_VERIFIED`.
