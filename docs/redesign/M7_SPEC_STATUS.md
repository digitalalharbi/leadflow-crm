# M7 — status against MOHTAM_MASTER_SPEC (sections 3, 4.4, 5, lane M7)

Read from `origin/develop` by `git grep` on 2026-12-27. Status words: IMPLEMENTED_NOT_VERIFIED means code and tests exist, nothing was seen on production.
"Not found" means no hit in `backend/app` for the term named, not a proof that nothing similar exists.

| Item (spec) | Status | Evidence |
|---|---|---|
| 3. Raw record kept (`provider_payload`), pruned by policy | IMPLEMENTED_NOT_VERIFIED | `leads.provider_payload`, `PrunePayloads` command, `FormMappingPreview` |
| 3. Schema version of the raw record | Not found | no `schema_version` in `backend/app`; form versions exist (`LandingFormVersion`), the raw record carries none |
| 3. Person vs registrations; dedup by event id / trusted identity, never by name | IMPLEMENTED_NOT_VERIFIED | `AttributionLedger` / `AttributionResolver` (event id), phone five ways (CLAUDE.md rule, `FormPhoneFiveWaysTest` in #989) |
| 3. Phone, email, source normalisation and aliases (snap = snapchat) | IMPLEMENTED_NOT_VERIFIED | `PlatformCapabilities`, `AdPlatform` aliases; phone normaliser |
| 3. Dynamic form fields, questions, answers, versions, audited answer maps | IMPLEMENTED_NOT_VERIFIED | `LandingFormVersion`, `FormAnalytics`, `FormAnswerAnalytics` (#979), `CustomFieldsEndToEndTest` (#1054) |
| 3. Link project, product, country, source, account, campaign, ad set, ad, content, form, page | PARTIAL | project, source, campaign, ad set, ad, form, page exist; country/region/city with source and precision in #1023 (open); ad ids from the ad URL in #1041 (open); product: no `product_id` found, account and content not checked per lead |
| 3. First / last touch, touch log, stated policy, confirmed / inferred / unknown | IMPLEMENTED_NOT_VERIFIED | `AttributionLedger` (first touch), `AttributionResolver` (last touch, inferred), `Attribution::attachLead`; a later touch never replaces the original source |
| 3. Historical import: trial, match, preview, audit, undo | IMPLEMENTED_NOT_VERIFIED | `history_imported_at` rule, `AttributionBackfill`, `BackfillAttribution` and `BackfillGeography` (dry run unless `--apply`); undo covered for attribution only (`AttributionLedger`) |
| 4.4 Per form, question, answer, version analysis | IMPLEMENTED_NOT_VERIFIED | `FormAnalytics`, `FormAnswerAnalytics`, #943 aftercare |
| 4.4 Page, link, QR, referral, partner, conversation, call analysis | PARTIAL | `LinkAnalytics`, `LinkBreakdown`, `EntryLevels` (this PR adds the list behind each level), `WhatsappLedger`, `LeadOrigins` referral; partner not checked |
| 4.4 No CPM without impressions; absent spend is not zero | IMPLEMENTED_NOT_VERIFIED | null / "—" convention in `EntryLevels`, `AdMacros`, `geoLine` |
| Direct vs unknown | IMPLEMENTED_NOT_VERIFIED | `EntryLevels`: direct = no mark and no platform named, unknown = names a platform, traced no further; each now opens its list |
| 5. CampaignsHub as performance reference (contracts, owners, sync, freshness) | Not found | no `CampaignsHub` string in `backend/app`; needs an API contract from the owner, not a code-only task |
| 5. Direct platform connection without double-counting spend | Not checked | outside M7 |
| 5. Re-send confirmed conversions to platforms with approval and dedup | IMPLEMENTED_NOT_VERIFIED | `Domain/Conversions` exporters (Meta, Google), `SweepConversionExports`, `OutcomeCapabilities`; approval gate not re-read here |
| M7 QR, direct sources, fields; sign-up and match journey | IMPLEMENTED_NOT_VERIFIED | `LinkEndToEndJourneyTest` (#997), `TrackingRedirectController`, `EntryLevels` |
