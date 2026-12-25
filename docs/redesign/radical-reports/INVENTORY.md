# Report and analytics inventory (generated from `frontend/src/App.tsx` and `Reports.tsx`)

## Routes

| Route | State |
|---|---|
| `/campaigns` | tabs overview/operations/revenue; not yet rebuilt |
| `/campaigns/:id` | not yet rebuilt |
| `/creatives` | not yet rebuilt |
| `/dashboard` | DashboardFunnel (shared funnel board); not yet reviewed as a whole |
| `/data-quality` | not yet rebuilt |
| `/insights` | not reviewed |
| `/insights/:slug` | not reviewed |
| `/pipeline` | not in this lane |
| `/r/:token` | ReportView: page + slides, no category tab bar (#586) |
| `/reports` | 7 group pills over 13 views (this branch) |
| `/reports/share/:token` | same as /r/:token |
| `/tracking` | not yet rebuilt |
| `/tracking/forms/:id` | not reviewed |
| `/visits` | not in this lane |

## Views inside `/reports`

| Group | View | On shared boards |
|---|---|---|
| summary | overview | yes: FunnelBoard + TrendsBoard (#586) |
| summary | weekly | no: KpiCard tiles + lists (WeeklyReportsTab) |
| performance | decision | partly: DecisionBoards with KpiCard tiles |
| performance | drivers | yes: RankedRingBoard (#586) |
| performance | marketing | yes: ChainSections via ReportBoards |
| sources | platforms | yes: PlatformsSection/SourcesSection |
| sources | campaigns | yes: CampaignsSection |
| sales | quality | yes: ChainSections |
| sales | intel | yes: SalesIntelSections |
| sales | lost | yes: LossReasonsSection |
| team | team | partly: TeamBoard on boards; SalesIntelligence still KpiCard tiles |
| real_estate | real_estate | yes: RealEstateSection |
| share | share | builder: settings registry exists (ShareTab, ReportTemplates::components()) |
