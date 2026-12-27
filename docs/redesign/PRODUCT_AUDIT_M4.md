# Product audit, M4: Marketing Intelligence (section 5)

Read from the code on `origin/develop` at 175291df, 26 Dec 2026. "Real" means UI to server to data, not a display. Nothing here was run against Nasl or Rawaq.

| Capability | State | Where | Gap and next step |
|---|---|---|---|
| Lead sources, campaigns, ads, content as one chain | Partial | `ProjectLeadSources` (sources), `/campaigns`, `/creatives`, project files | Four screens, no single path from a source to its campaigns to its ads. Needs a drill from a source row to the campaigns and creatives of that platform. Not started |
| Journey from source to conversion | Real | `LeadFunnel`, `SourceAttribution`, `/reports` marketing-sales | One funnel rule everywhere (`LeadFunnel::counts`) |
| One UTM, campaign id and platform vocabulary | Partial | `PlatformCapabilities::sourceOf` (aliases), `LeadOrigins`, tracking | Tracking and home merge aliases (snap, snapchat; facebook, instagram into meta). `SourceAttribution` (reports, digest) still groups the raw `leads.platform`, so snap and snapchat read as two rows there. Next: group through `sourceOf` and keep the name leads use most, as home does |
| "Unknown" source | Partial | `SourceAttribution`: no platform becomes `unknown` | Honest, but it hides the reason (no UTM, no click id, a bare form). `LeadOrigins` already names five classes; the report row should link to them |
| Quality per source / campaign / content | Partial | `CampaignQuality` (campaign), `SourceAttribution` (source) | Per content item (creative, page) is not computed from leads. Not started |
| Cost per qualified, opportunity and sale | Real, gated | `CampaignMetrics` | A dash when no spend is synced (`spend` null), never zero. Cost per opportunity needs an opportunity stage definition: not done |
| Marketing against sales | Partial | `marketing_sales` report section | Side by side by platform; no rep-level view of the same sources |
| Sources that bring unqualified leads | **Done in this PR** | `SourceQualityList` | Flag is against the workspace's own qualified rate, needs 10 or more leads |
| Why campaign leads were lost | **Done in this PR** | `SourceAttribution` rows carry `lost` and the top three `lost_reasons` | Per campaign (not per source) still missing: needs the same grouped query over `campaign_ref_id` |
| Platform numbers apart from confirmed ones | Real | `ConversionHealth`, `confirmed` blocks, store figures apart | Verified by reading, not by a journey test |
| Send confirmed conversions to platforms | Real, awaiting credentials | `ConversionExport`, `/tracking` | `AWAITING_CREDENTIALS` per platform |
| Cards where a list serves the decision | Partial | Projects, sources, files, derived campaigns are rows (#734, #744, #746, #728) | Creatives stay cover cards by decision |

Order of value: (1) group `SourceAttribution` through `sourceOf` so every surface counts one source once; (2) lost reasons per campaign; (3) quality per content item; (4) the source to campaign to ad drill. Only the two lines marked "Done in this PR" are built here.

## Status after the M4 batch (#771, #776, #779, #782)

Built, `IMPLEMENTED_NOT_VERIFIED` (not seen on production): one source per platform family everywhere, loss reasons per source and per campaign, quality per content item on the one `qualified` rule, the source to campaign to ad drill with an exact lead list (`values`), cost per opportunity on `LeadFunnel::stages()['opportunity']`, and advice for a campaign, a source and an ad on the shared recommended-action contract with a before and since measure per campaign.

## Known gaps

| Gap | Where | Test that must exist when it is fixed |
|---|---|---|
| `/creatives` lists the ads of campaigns outside a project-limited person's projects, with zero numbers, because `Ad` has no project scope (leads are scoped, so no lead figure leaks, and advice needs 10 leads inside the scope) | `CreativePerformance::rows`, `Ad` model | `CreativesProjectScopeTest::test_a_project_limited_person_does_not_see_ads_of_other_projects` (names and counts), with the isolation case for a second workspace |
| Before and since is measured for a campaign only; a source or an ad shows the contract's own workspace-wide count | `CampaignAdvice::impact` | `CampaignAdviceTest`: a per-source and per-ad impact case, tenant isolation included |
| The browser journey stops at the report share; propose and approve in the browser are not driven | `frontend/e2e/specs/marketing-journey.spec.ts` | the same spec, with a base rate set for the fixture workspace |
| The attributed chain and cost per opportunity are not yet on a lead's workspace | `LeadWorkspaceController` (M5) | a lead workspace test that names the campaign, the ad and a null cost without spend |


## Impact per source, campaign and ad (measured by the server)

Each advice row carries `scope` (`source`: platform family, `campaign`: the campaign's external id, `ad`: the ad's external id) and the proposal posts it as `scope_kind`/`scope_ref` to `/recommended-actions`. The baseline at approval and the count at measuring are the server's own `LeadCounters` count over that scope's leads (a source counts every spelling of its family, snap and snapchat together). The earlier per-campaign before/since calculation in `CampaignAdvice` was removed. An item with no external id has no scope and cannot be proposed. Proof: `CampaignAdviceTest` (another workspace's leads on the same campaign reference are not counted) and `test_a_source_action_counts_every_spelling_of_the_source_and_nothing_of_another_workspace`. Status: IMPLEMENTED_NOT_VERIFIED.

## M4 hierarchy batch (#874, #877 and this one), `IMPLEMENTED_NOT_VERIFIED`

- `AdHierarchy` (`GET /ad-hierarchy`, `GET /leads/{uuid}/ad-chain`): account, campaign, ad set, ad, content, form, registration by the platform's own ids; an absent step is `unavailable`, `needs_connection` or `missing`, never zero. Each row's number is the length of `/leads?hier[...]`.
- `AdKpis` and the `ad_*` entries of `KpiRegistry` (`GET /ad-kpis`): a dash with a reason where there is no figure, no mixed currency, reach and frequency `not_provided` and never summed across platforms.
- `AdDiscovery` (`GET /ad-discovery`): unqualified sources against the workspace's own rate (from 10 leads), content shared by several ads read together with its fatigue, and attributed / direct / unknown kept apart (`/leads?origin[]=`).
- Not done: a screen for any of this (backend and API only), video figures (no columns stored), budget and schedule figures, per-content saturation by frequency (not stored), account and content names without a connected ad account.

## Metric availability by platform (from `AdMetricAvailability`; platform documentation, not checked against a live account)

| Metric | Meta | TikTok | Snapchat | Google Ads | LinkedIn | X | Kept today |
|---|---|---|---|---|---|---|---|
| Reach, frequency | api | api | api | partial | partial | partial | no |
| Video views, quartiles, completion | api | api | api | api | api | api | no |
| Average watch time | api | api | api | no | no | no | no |
| Budget, schedule, objective | api | api | api | api | api | api | yes (campaign row) |
| Bid strategy | api | api | api | api | api | api | no |

A metric that is `api` or `partial` and not kept reads `available_not_stored`; one the platform does not give reads `not_provided`; both show a dash with that reason, never zero. Storing the rest needs a migration (snapshot columns) and a sync that reads them: not started, and it needs no credential beyond the connected ad account.

### Waiting for the owner's approval (a migration is needed, nothing is built)

| Item | Why a migration | State |
|---|---|---|
| Video views, quartiles, completion | new `metric_snapshots` columns for each, plus a sync that reads them | WAITING FOR OWNER APPROVAL |
| Reach | one column per snapshot row; never summed across platforms (a person seen on two is one person) | WAITING FOR OWNER APPROVAL |
| Frequency | one column; read from the platform per level, never averaged across levels | WAITING FOR OWNER APPROVAL |
| Time distribution (hour of day, day of week) | a breakdown table or columns, and a sync that asks the platform for the hourly breakdown | WAITING FOR OWNER APPROVAL |

Until approved, each of these stays a dash with its reason (`available_not_stored` or `not_provided`). No migration for them is in any M4 pull request.

### Ad page: loss reasons and last call outcome

The page reads `GET /ad-kpis?breakdown=1` (M5, #896). The reasons are a split of the same leads as the "lost" figure and add up to it; the last call outcome counts only leads that have a call with an outcome. It adds no registry key and no second number. Isolation: `AdPagesIsolationTest` (`/creatives`, `/ad-kpis`, `/ad-hierarchy`, `/ad-detail` with the same platform ad id in two workspaces, and a third workspace with none) and `AdBreakdownTest`.

| Per-asset claims of a dynamic (multi-asset) ad | only one creative per ad is stored; separate asset claims need an asset table and a sync that reads them | WAITING FOR OWNER APPROVAL (migration and sync) |

### Merge order of the M4 stack

The pull requests are stacked, so each one's base is the previous feature branch and CI does not start on them until they target `develop`.

1. #874 (base `develop`, CI runs now)
2. #877
3. #881
4. #885
5. #893
6. #906 (merges M5's #896, which holds #890: merge those first)
7. #912
8. #919
9. #924

After one is merged, retarget the next to `develop` (GitHub does this on its own when the base branch is deleted at merge); CI then starts on it. Whoever merges coordinates the order; nothing here is merged by the M4 agent. `RoutePermission::AREAS` carries `ad-hierarchy`, `ad-kpis` (also in #890), `ad-discovery`, `ad-detail` and `ad-attribution`, each added in the commit that adds its route, so a conflict on that line is a union of the keys.

## State of the M4 stack (after #930)

Nine pull requests, stacked, none merged. Only #874 targets `develop`, so only it has CI (Backend, Frontend green; E2E skipped by the repo's rule). The others get CI when retargeted to `develop` after their predecessor merges. All are `IMPLEMENTED_NOT_VERIFIED`; none has been looked at signed in.

| PR | What | Base |
|---|---|---|
| #874 | hierarchy by native ids, `number = list`, `RoutePermission` areas | develop |
| #877 | ad figures through the registry (`ad-kpis`) | #874 |
| #881 | discovery: unqualified sources, shared content, direct vs unknown | #877 |
| #885 | single-ad page and discovery panel | #881 |
| #893 | preview, detail sheet, budget, availability matrix | #885 |
| #906 | loss reasons and last call outcome (reads M5's #896) | #893 |
| #912 | attribution split of an ad's leads | #906 |
| #919 | content: attribution split, per-platform claims, per-asset dash | #912 |
| #924 | quality at campaign, ad set and ad level | #919 |
| #930 | content and form quality, reach/frequency/video dashes, creatives open the ad page, consolidated isolation test, develop merged down | #924 |

### Risks of the stack

- One long chain: a change to a lower PR needs the ones above it re-checked; a red CI on one blocks the rest.
- #906 contains M5's #896 (which holds #890); merge those first or the diff shows M5's files twice.
- `RoutePermission::AREAS` line is touched by M4 and M5: resolve as a union of keys.
- `develop` was merged down into #930 on 2026-12-26; one conflict (`ChainSections.tsx`, a `projectId` added to the drill by develop beside the discovery panel) was resolved by keeping both. The rest merged cleanly.
- Layout checks ran on fixtures with mocked API, not on real data.

### What is still missing from the spec (sections 4 and 7) after #930

Built from existing tables: hierarchy and native ids, figures with dashes and reasons, discovery, content/form/ad/campaign/ad set quality, attribution split, loss reasons, last call outcome, number = list, isolation.

Not built:
1. Video metrics (views, quartiles, completion, average watch time), reach, frequency: need a migration and sync (waiting for the owner).
2. Time distribution, placements, geography, devices, demographics, audience and targeting: no table and no sync.
3. Per-asset claims for dynamic ads: migration and sync (waiting for the owner).
4. Landing page views, engagements and conversions as platform fields: not stored.
5. Comparison of periods and saved views on the ad page; export from it.
6. Content library comparisons by length, text, offer, CTA and placement (only format and fatigue exist).
7. Page, link, QR, partner, conversation and call analysis as their own sources (forms are covered through `form_id`).
8. ROAS and cost per sale on the ad page (M5 computes cost per won; revenue attribution per ad is not shown).
9. Recommendations with evidence on the ad page.
10. Any look at production: every item above that exists is not verified live.

### Update: previous period, export, content traits (PR on top of #930)

- Previous period on the ad page and the discovery split uses M8's contract and components (`pctChange`, `ChangePill`): the `previous` key and the pills exist only when the comparison is on; a window with no leads is null and a value that cannot be compared is a dash, never zero; the percentage comes from raw values.
- CSV export of the ads list (`/creatives/export`) and of discovery (`/ad-discovery/export`) through `CsvWriter` (formula protection); absent figures are empty cells; the number of lines equals the rows on the screen.
- Content comparison (`/ad-content-compare`) by what is stored only: format, call to action and text length (headline plus body: short under 60, medium under 160, long above). Each row opens `/leads?trait[...]`.
- Still waiting for the owner (not stored, migration and sync needed): video length, placement, landing page of the ad, and the other items above.
