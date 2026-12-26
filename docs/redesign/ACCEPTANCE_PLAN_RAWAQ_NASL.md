# Acceptance plan: Rawaq and Nasl (section 12 of both specs)

Owner: M10. Scope: `MOHTAM_LEAD_INTELLIGENCE_TRANSFORMATION.md` section 12 and
`MOHTAM_DEEP_ADVERTISING_INTELLIGENCE.md` sections 9, 11 and 12.

## Ground rules

- Real Rawaq and Nasl data is **read-only**. No edit, no import, no send, no automation run against those workspaces.
- Every write check (import, intake, digest, alert, send) runs in an **isolated test workspace** with labelled demo data.
- A real import from either workspace needs the owner's explicit approval, named per workspace.
- Support-session access to the owner account is read-only and audited (owner approval recorded by the coordinator).
- Status words: `VERIFIED` (proven, evidence named), `IMPLEMENTED_NOT_VERIFIED`, `AWAITING_CREDENTIALS`, `BLOCKED_EXTERNAL`,
  `NOT_STARTED`. Nothing here is `LIVE_VERIFIED` until a real round trip is seen in the product.
- The figure 93.9% is `LeadCounters::attributionCoverage`. It is never a completion figure.

## A. Lead intelligence (section 12 of the transformation spec)

| # | Acceptance item | How it is checked | Where | Status today |
|---|---|---|---|---|
| A1 | Platform totals, Mohtam totals and the follow-up sheet agree for the same period, and every difference is explained | Read-only pull of the three counts per period; a difference table with a named cause per row (duplicates, unattributed, sheet-only, platform-only) | Real Rawaq, Nasl (read-only) | NOT_STARTED. Needs the read-only support session |
| A2 | Historical import loses nothing and duplicates nothing | Import a labelled fixture with the five Saudi phone spellings, repeats and sheet-only rows; compare counts before and after; re-run is a no-op | Isolated workspace | IMPLEMENTED_NOT_VERIFIED. Backend: `CsvImportTest`, `DuplicateMatcherTest`, `BackfillHistoryImportedLeadsTest`. No browser journey |
| A3 | New leads arrive automatically | Post a fixture lead to the webhook and a sheet row; see lead, owner, alert and Work Now entry | Isolated workspace | IMPLEMENTED_NOT_VERIFIED. M7 owns the journey; local PHP 8.3 cannot create leads, so CI decides |
| A4 | Indicators and analytics equal the underlying rows | For each card: the number equals the length of the list it opens (LeadCounters rule); compare with a SQL count in the test workspace | Isolated workspace, then read-only on real | IMPLEMENTED_NOT_VERIFIED. `check-kpi-definitions` has known screen-side derivations above baseline (M8) |
| A5 | External shared report opens and reads well on phone and desktop | Open the share link at 320, 390, 768, 1440; no sideways scroll; numbers equal the internal report | Isolated workspace, then a real link read-only | IMPLEMENTED_NOT_VERIFIED. `shared-report-slides.spec.ts`, mobile sweep. Not looked at on production |
| A6 | Daily and weekly digests reach test recipients with correct numbers | Trigger digests for the test workspace to reserved test addresses; compare numbers with the dashboard | Isolated workspace | IMPLEMENTED_NOT_VERIFIED. `DailyDigestTest`, `DigestsCoverTheBriefTest`, `EmailAlertsAndDigestsTest`. Platform mail still fails authentication, so no delivery proof |
| A7 | Operational alerts fire and carry the right link | Create the trigger conditions in the test workspace; read the alert rows and the link target | Isolated workspace | IMPLEMENTED_NOT_VERIFIED. `ImportantAlertsTest`, `InstantAlertsCoverTheJourneyTest`, `email-alerts.spec.ts` |
| A8 | Permissions, workspace isolation and personal-data protection hold | Each role opens each screen; a foreign uuid answers 404; marketing manager sees no contact or personal data | Isolated workspace; real workspaces by role matrix read-only | VERIFIED in CI for the covered routes (`TenantIsolationTest`, `CompanyIsolationMatrixTest`, `MarketingManagerLeadPrivacyTest`, `tenant-isolation.spec.ts`). Not seen on production |
| A9 | No regression of existing functions | Full CI on the release head; production smoke; a read-only walk of the page list in `RELEASE_2026-12-26.md` | CI, production | CI green on the last release; `DEPLOYED_SMOKE_PASS` only |

## B. Deep advertising intelligence (Rawaq and Nasl as the reference)

| # | Acceptance item | How it is checked | Status today |
|---|---|---|---|
| B1 | Platform data matches the platform's own console for the period | Read-only comparison of spend, results and leads per campaign against the platform export | NOT_STARTED. Needs the ad-account connection to be readable for each workspace |
| B2 | Customers match campaign, ad and form | For a sample of leads per source: the stored campaign, ad and form ids equal the platform record | NOT_STARTED. Depends on M8 ad-level attribution work |
| B3 | Attribution kinds are separate: platform-claimed, received, unique customers, confirmed-id, inferred, unattributed, confirmed sales | Each kind has its own number and definition; the sum of the kinds explains the total; unavailable data shows "not available", never 0 | IMPLEMENTED_NOT_VERIFIED. Partly covered by `LeadCounters`; ad-level isolation in `/creatives` was a known gap, owner M8 |
| B4 | KPI accuracy: source, definition, period and attribution level shown on every KPI | Registry check (`check-kpi-definitions`) plus a spot read of 10 KPIs against SQL | IMPLEMENTED_NOT_VERIFIED. Registry branch is M8; `check-kpi-definitions` passes on develop after #845 (76 derivations, baseline 76) |
| B5 | Analytics completeness: cheap-poor-quality ads, expensive-good-quality ads, best qualifying content, forms bringing unfit leads, gap between ad and operational results | Each recommendation shows reason, evidence, confidence and proposed action; none applies a change by itself | IMPLEMENTED_NOT_VERIFIED. Recommended-action work is M8; no real-data run |
| B6 | External reports carry the new analytics with a detail-level control | Add each analytics block to a shared report; the link shows only the chosen level; no personal data | IMPLEMENTED_NOT_VERIFIED |
| B7 | Daily, weekly, monthly digests and ad-performance alerts | As A6 and A7, plus an ad-performance change alert in the test workspace | IMPLEMENTED_NOT_VERIFIED |
| B8 | Permissions and isolation for ads, creatives and reports | Foreign campaign, ad, creative and report ids answer 404; a role without analytics access gets no KPI request (fixed in #835) | IMPLEMENTED_NOT_VERIFIED. `/creatives` isolation is pinned on develop by `CreativesProjectScopeTest` (foreign-workspace ad uuid is 404; project-limited person does not see other projects' ads; owner still sees all). Not run by this agent locally (PHP 8.3), CI decides |
| B9 | Phone and desktop UX of the ad screens | Playwright at 320, 390, 768, 1440; compact baseline does not rise; no sideways scroll | IMPLEMENTED_NOT_VERIFIED. Compact baseline measured on a fixture tenant only |

## C. Order of work

1. Isolated test workspace with labelled fixtures (five phone spellings, repeats, sheet-only rows, two campaigns with ad ids). Run A2, A3, A6, A7, B6 there first.
2. Read-only support session on Rawaq, then Nasl: A1, A4, B1, B2, B4 (read and compare only, no writes).
3. Role walk on both workspaces: A8, B8 (read only).
4. Phone and desktop pass: A5, B9.
5. Record each result here with its evidence and move the status. Anything that needs a real import, a real send or mail stays `BLOCKED_EXTERNAL` or waits for the owner.

## D. What blocks real proof today

- Platform mail fails authentication (`MAIL_PASSWORD`, owner only), so no digest or alert delivery can be shown to an inbox.
- Ad-platform apps and credentials are owner-registered; without them B1 and B2 cannot run.
- Production has been seen only by curl and smoke; no signed-in look at the new screens by this agent.
