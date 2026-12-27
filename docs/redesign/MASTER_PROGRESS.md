# Master progress register

Reference: [`MOHTAM_MASTER_SPEC.md`](MOHTAM_MASTER_SPEC.md) (binding). Owner: M10 keeps this file; each agent report updates its rows.

## How to read this

- Status vocabulary: `NOT_STARTED`, `IN_PROGRESS`, `IMPLEMENTED_NOT_VERIFIED`, `TESTED`, `MERGED`, `DEPLOYED_SMOKE_PASS`, `LIVE_VERIFIED`, `BLOCKED`.
- First audit: read from the code on `develop` `73584005` (file names and test names), not from memory. **Presence of a class is not proof it works.** Nothing here is `TESTED` by this audit, and nothing is `LIVE_VERIFIED`.
- Audit depth: file and route presence only. Per-row depth is marked in the Gap column; a row that says 'not confirmed' still needs a code read by its owner.
- Real Rawaq and Nasl data is read-only. Writes are verified in an isolated test workspace.

## Separate measures (never one number from tests)

| Measure | Numerator / denominator | Value | Source |
|---|---|---|---|
| Requirement rows audited | rows in this file | 34 requirement rows + 18 acceptance rows | this file |
| Rows `IMPLEMENTED_NOT_VERIFIED` or better by code presence | 29 of 34 requirement rows | 85% presence only; not completeness | first audit |
| Rows `NOT_STARTED` | 4 of 34 | 12% | first audit |
| Rows `BLOCKED` | 1 of 34 (mail) | 3% | first audit |
| Acceptance rows A01-A18 verified | 0 of 18 | 0% | none run on real sources |
| Journeys with a real spec | see `PROGRESS.md` seven-journey table | maintained there | `journeys.json` |
| Function completeness, data accuracy, integrations proven, design, security proof, deployment, live verification | not yet measured with a denominator | not stated | each needs its own check; M10 will add them as evidence arrives |

## Requirements (sections 2-12)

| ID | Requirement | Owner | Status | Gap and evidence found | Proof | Dependencies | PR | Release | Verification |
|---|---|---|---|---|---|---|---|---|---|
| S2-01 | Ad-platform connectors (Snapchat, Meta, TikTok, Google Ads, LinkedIn, X): accounts, campaigns, forms, leads, performance | M3 | IMPLEMENTED_NOT_VERIFIED | Lead providers exist for all six (`Services/Integrations/Providers/*LeadProvider.php`, Snapchat/Meta webhook controllers, `AdOAuthController`, `MetaOAuthController`). Performance, campaigns and ads pull is not shown by the file list; no real platform round trip; apps need owner credentials | Provider classes; no live evidence | Owner registers platform apps | see open PRs | - | none live |
| S2-02 | Websites and landing pages: SDK, forms, UTM, click ids, session | M7 | IMPLEMENTED_NOT_VERIFIED | `PublicLandingController`, `TrackBeaconController`, `TrackingLink/Origins/Health` controllers, `LandingFormController`. Click-id and session coverage unmeasured | Controllers present | - | see open PRs | - | none live |
| S2-03 | Mohtam forms and external forms: link, embed, API, field schema, versions | M7 | IMPLEMENTED_NOT_VERIFIED | `ExternalFormController`, `FormAssetController`, `FormPublicKeyController`, `LeadAnswerController`. Form versions not confirmed | Controllers present | - | see open PRs | - | none live |
| S2-04 | WhatsApp and chat channels: inbound, outbound, delivery, link to lead | M6 | IMPLEMENTED_NOT_VERIFIED | Cloud, WSLA and mock providers, `InboundWhatsappProcessor`, delivery controllers. No real send (never without approval); WSLA payload shape undocumented | Services present; WSLA live test pending | Provider credentials | see open PRs | - | none live |
| S2-05 | Email: receive replies, thread to lead, send, delivery status | M6 | BLOCKED | `MailboxController`, `MailboxOAuthController`, `EmailManager`, `EmailDeliveryController`. Platform mail fails authentication (`email_auth_failure count=642`, sent_after=0) | Deploy log | Owner: rotate MAIL_PASSWORD | see open PRs | - | none live |
| S2-06 | Phone and call centres: call logs, result, duration | M6 | IMPLEMENTED_NOT_VERIFIED | `CallSettingsController`, `TwilioStatusController`. Provider coverage unconfirmed; no unmeasured-call claims allowed | Controllers present | Provider | see open PRs | - | none live |
| S2-07 | External CRM and partners: API, webhook, id maps, directional sync | M3 | IMPLEMENTED_NOT_VERIFIED | `PartnerController`, `WebhookSubscriptionController`, `PublicApiController`, `GenericWebhookProvider`. Field maps and loop prevention not audited | Controllers present | - | see open PRs | - | none live |
| S2-08 | QR, smart links, referrals, direct visits | M7 | IMPLEMENTED_NOT_VERIFIED | `TrackingLinkController`, `TrackingDestinationController`. QR and referral coverage not confirmed | Controllers present | - | see open PRs | - | none live |
| S2-09 | Google Sheets, CSV/Excel, manual: historical import with preview and match | M3 | IMPLEMENTED_NOT_VERIFIED | `GoogleSheetsProvider`, `CsvImportProvider`, `ImportController`, `SheetSourceController`; `CsvImportTest`, `BackfillHistoryImportedLeadsTest`. No dry-run-then-approve journey on Rawaq data | Backend tests | Owner approval for real import | see open PRs | - | none live |
| S2-10 | Extensible connector: auth, field schema, monitoring, contract tests, docs | M3 | IMPLEMENTED_NOT_VERIFIED | `LeadProviderInterface`, `ProviderRegistry`, `AbstractLeadProvider`. Contract tests and per-source capability docs not confirmed | Interface present | - | see open PRs | - | none live |
| S2-11 | Integration lifecycle: discovery, field maps, test, token renewal, retry/backoff, dead letter, signature and replay checks, per-connector health and lag | M3 | IMPLEMENTED_NOT_VERIFIED | `IntegrationHubController`, `IntegrationCatchupController`, `SourceCatchUp`, `RateLimited`, `PullWindow`, `IntakeLedgerController`, sync-health endpoint. Dead-letter queue and per-connector lag not confirmed | Services present | - | see open PRs | - | none live |
| S2-12 | Capability matrix per source with real coverage proof against the source | M3 | NOT_STARTED | No matrix document found; connected status is not coverage proof | - | - | see open PRs | - | none live |
| S3-01 | Raw record kept per retention policy with external id, event time, schema version | M3 | IMPLEMENTED_NOT_VERIFIED | `provider_payload` kept hidden from the API; intake ledger. Schema-version field unconfirmed | Model and ledger | - | see open PRs | - | none live |
| S3-02 | Unique person separate from registrations, interactions, opportunities; dedupe within workspace | M5 | IMPLEMENTED_NOT_VERIFIED | `DuplicateMatcherTest`, `DuplicateRuleTest`; phone key normalisation. Person-versus-registration model not confirmed | Backend tests | - | see open PRs | - | none live |
| S3-03 | Normalise phone, email, source, currency, time; aliases like snap/snapchat | M3 | IMPLEMENTED_NOT_VERIFIED | `PhoneNormalizerTest`. Source alias map and currency not confirmed | Backend tests | - | see open PRs | - | none live |
| S3-04 | Dynamic form fields, questions, answers, versions, audited answer maps | M7 | IMPLEMENTED_NOT_VERIFIED | `LeadAnswer`, `ProjectQuestionController`, `LeadAnswerController`. Version history not confirmed | Model and controllers | - | see open PRs | - | none live |
| S3-05 | Link project, product, country, source, account, campaign, ad set, ad, content, form, page where evidence exists | M4 | IN_PROGRESS | `AttributionController`, `ConversionLedgerController`, `AttributionCoverageController`; ad-level link is M8/M4 work in flight | Controllers present | PRs in flight | see open PRs | - | none live |
| S3-06 | First/last touch, interaction log, declared policy, confirmed/inferred/unknown, original source preserved | M4 | IMPLEMENTED_NOT_VERIFIED | Attribution coverage exists (`LeadCounters::attributionCoverage`). Touch log and policy display not confirmed | Controller present | - | see open PRs | - | none live |
| S3-07 | Historical trial import then match, follow-up results, conflicts by preview and approval, audit, undo | M3 | NOT_STARTED | No dry-run/approve/undo journey confirmed for Rawaq data | - | Owner approval | see open PRs | - | none live |
| S4-01 | Analysis levels: platform, account, campaign, ad set, ad, content, form, page, source | M4 | IN_PROGRESS | Campaign and creative controllers exist; per-ad analytics and isolation (`CreativesProjectScopeTest`) present. Full ladder not confirmed | Tests and controllers | - | see open PRs | - | none live |
| S4-02 | Ad KPIs with source, definition, period and attribution level shown | M8 | IN_PROGRESS | KPI registry branch (M8); `check-kpi-definitions` passes after #845 (76 derivations, baseline 76 means derivations are not yet moved to the registry) | Check output | - | see open PRs | - | none live |
| S4-03 | Ad and content detail: creative, copy, quality, sales outcome | M4 | IMPLEMENTED_NOT_VERIFIED | `CreativeController`, `CreativeDraft`; sale outcome per ad not confirmed | - | - | see open PRs | - | none live |
| S4-04 | Forms, pages and non-ad sources analysed with the same rigour | M7 | NOT_STARTED | Not confirmed in code | - | - | see open PRs | - | none live |
| S5-01 | CampaignsHub link: data pulled, no doubled data, Mohtam works alone when connectors exist | M4 | IMPLEMENTED_NOT_VERIFIED | `McpController` and partner API exist; a CampaignsHub reader is not confirmed | - | CampaignsHub access | see open PRs | - | none live |
| S6-01 | Customer 360: one record with source, ad, answers, messages, tasks, deals | M5 | IMPLEMENTED_NOT_VERIFIED | `LeadWorkspaceController`, `JourneyController`, `ConversionLedgerController` | - | - | see open PRs | - | none live |
| S6-02 | Qualification, distribution, priority, follow-up, opportunity, close | M5 | IMPLEMENTED_NOT_VERIFIED | `QualificationController`, `WorkQueueController`, `DealClosingController`, `FollowUpPlanController` | Controllers and tests | - | see open PRs | - | none live |
| S6-03 | Rep and manager complete journey | M5 | IN_PROGRESS | `manager-journey.spec.ts`, `lead-journey.spec.ts` exist; CI decides, not run locally | Specs | - | see open PRs | - | none live |
| S7-01 | Analytics and reports on CampaignsHub philosophy: boards, funnel, ranked table, trends pills | M8 | IN_PROGRESS | `ReportBoardsController`, report layout; board components in flight | - | - | see open PRs | - | none live |
| S7-02 | Replace Rawaq dashboard (7.1) and calculation rules (7.2) | M8 | IN_PROGRESS | Gap read read-only from the sheet's section headers (no customer data): `docs/redesign/M8_RAWAQ_DASHBOARD_GAP.md` (#935). Source/status breakdown (#875/#882) on develop; cross-tab (#951, internal only), purchase-form dimensions (#937), contact method from the activity log (#939), owner/ad (#923), earlier period (#916 #922 #927 #932 #940 #947) in open PRs. Country awaits the owner (#938) | Tests named in each PR | - | see open PRs | - | none live |
| S8-01 | External reports: live and frozen links, customise, share, revoke, expire, isolation, privacy | M8 | IMPLEMENTED_NOT_VERIFIED | `ReportShareController`, `shared-report-slides.spec.ts`, `ReportLifecycleTest` | Tests | - | see open PRs | - | none live |
| S9-01 | Daily/weekly/monthly digests and alerts, delivery log | M6 | IMPLEMENTED_NOT_VERIFIED | `DailyDigestTest`, `MonthlyExecutiveDigestTest`, `ImportantAlertsTest`, `NotificationController`. No delivery to an inbox proven (mail blocked) | Backend tests | MAIL_PASSWORD | see open PRs | - | none live |
| S10-01 | Automation and AI agents: simulate, safe execute, explain, impact, conflict prevention | M9 | IN_PROGRESS | `AutomationRuleController`, `AgentController`, `ActionProposalController`, `RecommendedActionController`; `AutomationJourneyTest` (server only, no UI e2e) | Backend test | - | see open PRs | - | none live |
| S11-01 | Design and UX: compact, phone first, no sideways scroll, shared library | M1 | IN_PROGRESS | Compact baseline file; PROGRESS.md; measured on a fixture tenant, not production | docs/redesign/PROGRESS.md | - | see open PRs | - | none live |
| S12-01 | Governance, permissions, company and project isolation, platform owner | M2 | IMPLEMENTED_NOT_VERIFIED | `TenantIsolationTest`, `CompanyIsolationMatrixTest`, `IsolationRound4Test`, `HideRestrictedFields` | CI | - | see open PRs | - | none live |
| S12-02 | Security, reliability, performance: queues, sync failure, restore, safe migrations | M10 | IMPLEMENTED_NOT_VERIFIED | Deploy runs record `RESTORE CHECK: PASS` and migrations DONE; no before/after performance measurement kept | Deploy log 51951161890 | - | see open PRs | - | none live |

## Acceptance A01-A18

| ID | Criterion | Owner | Status | Gap | Verification |
|---|---|---|---|---|---|
| A01 | Every currently supported source: inventory, capability matrix, connection/receive/match test | M3 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A02 | A direct non-ad source to customer and report | M7 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A03 | Repeat and catch-up: replay or sync does not double customer or message | M3 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A04 | Rawaq import: dry run, historical match, follow-up results, differences explained | M3 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A05 | Ad to sale: trusted ids, performance, content, form, customer, sale outcome | M4 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A06 | Forms and fields: dynamic question/answer linked to qualification and sale | M7 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A07 | Rep and manager journey end to end | M5 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A08 | Communication: in, out, correct link, delivery, failure, dedupe, broken channel | M6 | IMPLEMENTED_NOT_VERIFIED | Backend/spec coverage exists; no real or documented simulated run yet | none live |
| A09 | Analytics: every KPI reconciled with denominator, period, drilldown, export, comparison | M8 | IMPLEMENTED_NOT_VERIFIED | Backend/spec coverage exists; no real or documented simulated run yet | none live |
| A10 | External reports: live and frozen, customise, share, revoke, expire, isolation, privacy | M8 | IMPLEMENTED_NOT_VERIFIED | Backend/spec coverage exists; no real or documented simulated run yet | none live |
| A11 | Daily and weekly digests to test recipients with delivery log | M6 | IMPLEMENTED_NOT_VERIFIED | Backend/spec coverage exists; no real or documented simulated run yet | none live |
| A12 | Alerts: real or documented simulated problem, dedupe, recovery | M9 | IMPLEMENTED_NOT_VERIFIED | Backend/spec coverage exists; no real or documented simulated run yet | none live |
| A13 | Automation and AI: simulate, safe execute, explain, impact, conflict prevention | M9 | IMPLEMENTED_NOT_VERIFIED | Backend/spec coverage exists; no real or documented simulated run yet | none live |
| A14 | Security: permission and two-workspace isolation tests for each sensitive path and external links | M2 | IMPLEMENTED_NOT_VERIFIED | Isolation and privacy tests exist in CI; no production look | none live |
| A15 | UX: all pages, tabs, roles, sizes, before/after | M1 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |
| A16 | Performance and reliability: before/after, queues, sync, failure, restore, safe migrations | M10 | IN_PROGRESS | CI speed work opened as #950 (production-build browser suite, affected specs on PRs, checks on stacked PRs); timing capture added, weighted shards pending; local PHP stays 8.3 (hosts blocked) | none live |
| A17 | Production: target SHA deployed, read-only live check on Nasl and Rawaq, functional and visual evidence | M10 | IN_PROGRESS | Release 2026-12-26-a: DEPLOYED_SMOKE_PASS (66d437d0). Release -b (7768ae44) running. No signed-in read-only look at Nasl/Rawaq | none live |
| A18 | Independence: Mohtam runs without CampaignsHub when connectors exist, no doubled data on link | M4 | NOT_STARTED | No run against real sources or a prepared test workspace yet | none live |

## M8 not measured (stated, not hidden)

- Widths 320, 390, 768 and 1084 for the earlier-period pills (#947), the breakdown panel (#913, #929) and the cross-tab: no browser run; `mobile.spec` in CI is the check and has not covered these screens yet.
- Cross-tab has no screen yet (backend only, #951); it is internal only, external sharing waits for the owner's decision (c) in #938.
- Every M8 item here is `IMPLEMENTED_NOT_VERIFIED`: nothing was looked at on production, no real-source run.
- `quality` and `marketing_sales` earlier-period figures exist (`previous_totals`) but their screens were not re-measured.

## Release train

- Rule: no release PR while a production deploy is queued or running.
- Releases so far from this program: 2026-12-26-a (`66d437d0`, `DEPLOYED_SMOKE_PASS`), 2026-12-26-b (`7768ae44`, deploy in progress at the time of writing).
- Merge agent coordination: work should reach `develop` in batches and `develop` should be released as soon as no deploy is running, so it does not pile up.

## Owner-only blockers

Rotate `MAIL_PASSWORD`; platform ad apps and credentials; `mohtam:demo-access` on the VPS; plan prices; off-server backup destination; approval for any real import; CampaignsHub reader access.

## CI and environment work (2026-12-26)

| Item | State | Evidence |
|---|---|---|
| Browser suite on a production build | IMPLEMENTED_NOT_VERIFIED, PR #950 | Proven only by the first CI run of that PR |
| Affected browser specs on a PR (not named Playwright, gate untouched) | IMPLEMENTED_NOT_VERIFIED, PR #950 | Same |
| Checks on stacked PRs (trigger no longer names a base) | IMPLEMENTED_NOT_VERIFIED, PR #950 | Takes effect on the next push to each stacked PR |
| Duration-weighted shards | IN_PROGRESS | Timing report added; artifact host unreachable from here, so no weights yet |
| Local PHP 8.4 | BLOCKED | `ppa.launchpadcontent.net`, `packages.sury.org`, Docker registry unreachable; no Docker daemon; CI decides for lead-creating paths |
| Cleanup and shared-machine rules | IMPLEMENTED_NOT_VERIFIED, PR #950 | `scripts/dev-clean.sh`, `docs/redesign/DEV_ENVIRONMENT_RULES.md` |

## Open pull-request stacks (read from GitHub, 2026-12-26)

#874 (hierarchy) is merged, but the PRs stacked on it still point at its branch and had no CI because the trigger named only main and develop. Merge in this order, retargeting each to `develop` after its parent merges:

- Chain A: #877 (`feat/m4-kpis`, base `feat/m4-hierarchy`), then #881 (discovery), #885 (ad page), #893 (ad detail), #906 (ad breakdown UI), #912 (attribution), #919 (content attribution), #924 (quality levels), #930 (content and form quality). Each depends on the one before it.
- Chain B: #890 (M5 ad outcomes, on `feat/m4-kpis`), then #896 (ad breakdown), then #905 (Customer 360 ads). Needs #877 first.
- Chain C: #883 (registrations card, on `feat/m3-lead-source-answers`, whose PR #870 is merged): retarget to `develop`.
- Rule: no new work is layered on a branch that is not merged. New M4/M5 work waits for its parent to merge.

## Merge order proposed to the merge agent (read from GitHub and git, 2026-12-27)

Read first: PRs #877, #906 and #905 are **merged**, but into intermediate branches (`feat/m4-hierarchy`, `feat/m4-ad-detail`, `feat/m5-ad-breakdown`), not into `develop`. Their content is not on `develop`: `feat/m4-hierarchy` is 3 commits ahead of it, `feat/m4-ad-detail` 16, `feat/m4-content-form-quality` 21, `feat/m5-ad-breakdown` 10. A merged PR whose base is not `develop` does not count as delivered.

Containment (from `git merge-base --is-ancestor`): `m4-hierarchy` contains `m4-kpis`; `m4-ad-detail` contains `m4-ad-breakdown-ui` and `m5-ad-outcomes`; `m4-content-form-quality` contains `m4-ad-quality-levels`, `m4-content-attribution`, `m4-ad-attribution`, `m4-ad-breakdown-ui`, `m5-ad-outcomes`; `m5-ad-breakdown` contains `m5-ad-outcomes` and `m5-c360-ads`. `m4-discovery` and `m4-ad-page` contain none of the others.

Conflicts with current `develop` (from `git merge-tree`, not resolved): `backend/app/Domain/Access/RoutePermission.php` and `frontend/scripts/layout-guard.mjs` (every tip except `m4-hierarchy`); `frontend/src/components/reports/ChainSections.tsx` (`m4-ad-detail`); `frontend/src/i18n/ar.ts` and `en.ts` (`m5-c360-ads`). `feat/m4-hierarchy` merges cleanly.

### M4 and M5 (ad analytics)

1. `feat/m4-hierarchy` into `develop` (needs a new PR; #874 is closed). Clean. This carries #877.
2. Owners merge `develop` into each next tip, resolve `RoutePermission.php` and `layout-guard.mjs` once, push, and open a PR to `develop` for it, in this order: `m4-discovery` (#881), `m4-ad-page` (#885), `m4-ad-detail` (carries #893 and #906), `m4-content-form-quality` (carries #912, #919, #924, #930), `m5-ad-breakdown` (carries #890, #896, #905).
3. Do not open new work on any of these branches until its PR is on `develop`.

### M8 share-dimension stack (blocks the external link builder)

Files shared: #909 and #913 both change `BreakdownTab.tsx`, its test and the two i18n files; #913 and #970 also share `BreakdownPanel.tsx`; #909 and #970 also share `features/breakdown.ts`. #951 is already merged.

1. #909 first: it is the one that unblocks the share-link builder, and it is the oldest.
2. #913 next, after merging `develop` in (expect `BreakdownTab.tsx` and i18n).
3. #970 last, after merging `develop` in (expect `BreakdownPanel.tsx`, `BreakdownTab.tsx`, `breakdown.ts`, i18n).
Keep every hunk of each side; the i18n files conflict only by adjacent additions.

### M6 templates

#993 (`feat/m6-templates-1`, base `develop`) first, then #995 (base `templates-1`), then #996 (base `templates-2`); retarget each to `develop` after its parent merges.

### Still to check by the merge agent

Whether `develop` builds after each step; a green CI on the exact head of each PR (stacked PRs now get Backend and Frontend since #950; the browser suite runs on the release PR).
## CI speed options awaiting the owner (measured 2026-12-27, see `CI_SPEED_PROPOSAL.md`)

| Option | What it changes | Saves | State |
|---|---|---|---|
| A. No browser suite on pushes to `develop` | Gate shape (still runs on `release/*`, PRs into `main`, `main`, by hand) | Six of six recent develop-push runs were cancelled unfinished, so runner time with no verdict | OWNER DECISION |
| B. Parallel PHPUnit (`paratest`) | `composer.json`, `composer.lock`, per-process database | Backend test step 15-21 min cut by two to three times, no extra job | OWNER DECISION; lock update needs a network that reaches Packagist |
| C. Reuse the release PR's browser result on `main` | Production gate reads a verified reuse job | About six shards of runner time and 20-60 min of deploy wait per release | OWNER DECISION; written design in `CI_REUSE_DESIGN.md`, not applied |

The queue (19-56 min) is larger than the work (15-21 min), so splitting Backend into shards is not proposed.

## Clock root cause (2026-12-27)

The MyDayTest family failed because the application clock was frozen while three raw SQL fragments read PostgreSQL's real `now()`. `SqlClock::nowUtc()` (PR #1011) gives both the same instant under test and is the unchanged `(now() at time zone 'UTC')` otherwise; `SqlClockTest` proves the lead-counter rules are the same SQL without a frozen clock. IMPLEMENTED_NOT_VERIFIED until CI runs it.
## Red wave after UTC midnight, 2026-12-27 (cause and fix)

From about 00:00 UTC (03:00 Riyadh) Backend went red on unrelated PRs. Cause: tests and one product rule that mix the UTC date with the workspace day (Riyadh, UTC+3), or the application clock with the database clock.

| Test | Cause | Fix | State |
|---|---|---|---|
| MyDayTest "due later today..." | fixture `subHours(3)` is yesterday in Riyadh from 00:00 to 03:00; helper passed UTC to `LeadCounters::apply` | fixtures stay inside the workspace day, helper passes the workspace timezone | #1130, IMPLEMENTED_NOT_VERIFIED |
| LeadIntelligenceTest trend | `LeadIntelligence::trend()` bucketed by UTC date (product defect) | buckets by the workspace timezone | #1130 |
| AnomalyRulesTest "every new rule opens a list..." | fixture "inside the grace" was `now()->subHours(2)`; the detector counts whole UTC days, so after UTC midnight it is yesterday (5 instead of 4). Reproduced at 00:18 UTC | fixture is `now()` | #1130 |
| InterestedQueueTest sweep | not a clock defect: #1048 adds a `reply_overdue_backlog` alert to managers; the exact-list assertion needs the new kind | owner of #1048 updates the expectation | open |
| Raw SQL `now()` vs frozen test clock | one SQL fragment read two clocks | one application clock per SQL segment | #1128 (canonical); #1011 keeps `SqlClock` for `StageDwell` only |

Known gaps, not fixed: `PipelineOverview` still reads the database `now()` for `avg_age_days`; `AnomalyDetector` uses `CarbonImmutable::today()` (UTC) while the workspace day is Riyadh. Boundary tests: `DayBoundaryTest` (20 cases: 23:59 and 00:01 in Riyadh and UTC, Friday, Sunday, month end, new year).
