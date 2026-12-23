# Upgrade program — Mohtam to CampaignsHub's maturity

Owner's request of 12 December 2026. Standing rules are in `CLAUDE.md` › "The upgrade program". This file is the one
list of what is done and what is not; the gaps come from a read of CampaignsHub against Mohtam on the same day
(CampaignsHub's MCP and menu read from its `origin/main`, the rest from a checkout behind it).

Everything through #342 is deployed (v0.9.22, 13 December); "not verified" below means not tried against the real
platform. Status words are the ones in `CLAUDE.md`. "Built" below means merged or in an open pull request with tests; production
is stated only where it was verified.

## Built in this program

| Item | Status |
|---|---|
| Email studio: templates, design, preview, test, schedule, delivery log | LIVE (v0.9.18); platform mail fails authentication — BLOCKED_EXTERNAL (owner: `MAIL_PASSWORD`) |
| Email template parts, dragged into order | LIVE (v0.9.19) |
| Email template editor on one screen (`feat/visual-template-editor`): variables insert at the cursor of the subject or the body, a warning chip for any `{{token}}` the server would remove before sending (`templateText.ts`, the same rule as `TemplateRenderer`), write / preview as two chips on a phone beside the live server-rendered preview on a laptop, long template names clipped, the preview note an icon with a tooltip. WhatsApp keeps its phone-frame preview | Built — IMPLEMENTED_NOT_VERIFIED until released and checked on production. Frontend only: no backend, no migration |
| Approve / ignore / retry on automation entries; routine switches | LIVE (v0.9.18) |
| Scheduled agents written by the workspace | LIVE (v0.9.18) |
| Report share filters, sources section, inbox reply | LIVE (v0.9.18) |
| Inbox messaging gaps (`feat/inbox-messaging-gaps`, on top of #432): first-reply and out-of-hours auto-replies per workspace (`AutoReplies`, chips and a saved message per channel, once per conversation, quiet hours defer, a person's reply stops it, WhatsApp only through `WhatsappSender::sendSaved` so the 24-hour window and approved templates hold; out-of-hours uses the workspace's own working hours, unset = always open); WhatsApp written for later and taken back (`WhatsappSender::schedule`, `SendScheduledWhatsappMessage`, sweep `leadflow:sweep-inbox-messaging`); live variable preview in the template library; bulk inbox actions (read, unread, snooze, close, reopen, assign) through the single-action rules (`POST /inbox/bulk`) | IMPLEMENTED_NOT_VERIFIED: proven by `InboxMessagingGapsTest` on PostgreSQL with a faked Meta client; not tried with a real WhatsApp number, not on production |
| Suggested reply (needs an AI key) | LIVE (v0.9.18), not tried with a real key |
| Ad accounts connected by approval (OAuth) | Built, deployed in v0.9.22 — IMPLEMENTED_NOT_VERIFIED — AWAITING_CREDENTIALS (platform apps) |
| MCP: acts as its person across reads and safe changes; messages wait for approval | IMPLEMENTED_NOT_VERIFIED |
| Platform app keys entered in the admin console, with each return address shown (#338) | Built, deployed in v0.9.22 — IMPLEMENTED_NOT_VERIFIED |
| TikTok and Snapchat leads over the approved ad connection (#339) | Built, deployed in v0.9.22 — IMPLEMENTED_NOT_VERIFIED — AWAITING_CREDENTIALS |
| ChatGPT / Claude connect by approval, OAuth with PKCE (#340) | Built, deployed in v0.9.22 — IMPLEMENTED_NOT_VERIFIED — not tried with a real assistant |
| Historical lead import: dated as asked, no messages, rules, webhooks or response clocks | Built, deployed in v0.9.22 — IMPLEMENTED_NOT_VERIFIED — a platform may itself cap how far back it answers |
| Honest lead origins: five classes (tracked, campaign known, organic, untraceable, paid-without-campaign), a per-platform capability matrix, and one action per gap (`LeadOrigins`, `PlatformCapabilities`, `/tracking/origins`) | IMPLEMENTED_NOT_VERIFIED — fix/tracking-honest-sources; not yet on production |
| Lead counts: one definition per business number (`App\Domain\Leads\LeadCounters`); every card, endpoint and Leads-page filter reads it; imported history is out of every response-time measure | IMPLEMENTED_NOT_VERIFIED: proven by `UnifiedLeadCountsTest` on PostgreSQL, not yet checked against production data |
| Automation centre: no permanent skeleton (error / slow / retry on every panel), fewer parallel calls, ETag on catalogue endpoints, cached summary, indexed action log, delivery-health ring that counts failures, honest workload share and time-saved estimate, seven one-click journey templates (all switched off) | Built (`feat/automation-journey`) — IMPLEMENTED_NOT_VERIFIED until released and checked on production |
| Messaging (`feat/messaging-templates-delivery`): a library of 14 ready Saudi-dialect messages by journey stage (first contact, no answer, follow-up, appointment reminder, post-visit, reactivation, thank you; WhatsApp and email), installed switched off and once; `{{name\|fallback}}` safe fallbacks plus a final sweep so no braces reach a customer; Meta approval per WhatsApp template (draft / pending / approved / rejected + reason) and only an approved one may open a conversation outside the 24-hour window; sent / delivered / read / replied / failed per channel and per saved message with a dash where the provider gives no signal; failures grouped by reason and by whose move it is (mail login = platform owner; WhatsApp not connected / project without files = workspace admin); the automation success ring counts delivery and not set-up gaps; a nurture says which channel really carried it; tests can no longer reach a real provider (`Http::preventStrayRequests()`, `OutboundGuard`) | Built, IMPLEMENTED_NOT_VERIFIED: proven by `MessagingLibraryAndDeliveryTest` on PostgreSQL and Vitest; not released, not seen on production |
| Integrations: honest capability matrix (server + icons), app-key completeness / Test / rotation record in the console, reconnect state on each ad connection, no lingering skeleton on a failed read (`feat/integrations-admin-sync`) | Built — IMPLEMENTED_NOT_VERIFIED until released; platform tests use faked providers only |
| One console screen per provider app (Meta, TikTok, Snapchat, LinkedIn, Google Ads, Google Sheets, X, Gmail, Outlook): requirements checklist from each provider's own documentation (lines the page did not state say «verify with provider»), exact return/webhook addresses with copy, write-only keys (secret shows only «set», app id only its last four), a token-endpoint-only check, and the workspaces connected through it, trouble first (`feat/oauth-setup-console`) | Built — IMPLEMENTED_NOT_VERIFIED until released; fake HTTP only; TikTok and X cannot be checked from here by design |

| Integrations command centre: one board for every channel (state colour, last sync, in/out, failed, next run, one action), a failures drawer grouped by reason with per-item and bulk retry through the existing server paths (`GET /integrations/hub`, `/integrations/hub/failures`, `POST /integrations/hub/retry`; `feat/integration-hub-board`) | Built — IMPLEMENTED_NOT_VERIFIED: fakes only, nothing tried against a platform. Gmail/Outlook mailbox card and sync-health of the attribution branch join when their PRs land |
| Request cost and screen start: token stamp once a minute, cached platform settings, name-only project lists under one key, batched integration health, tenant-and-scope cache keys, two realtime channels at start, shared session restore, error-with-retry instead of a permanent skeleton on the panels listed in `docs/PERFORMANCE.md` | Built (`fix/app-bootstrap-performance`) — IMPLEMENTED_NOT_VERIFIED: measured locally only, nothing read on production |

| Three shared boards (funnel, ring + ranked list, period-vs-previous) in dashboard, reports and live/shared/snapshot reports; chip filters instead of selects on reports and dashboard; one default period (30 days) for both screens | Built in the shared-boards change — IMPLEMENTED_NOT_VERIFIED until it reaches production and is looked at in a browser |
| Report component registry (`ReportTemplates::components()`): type, choosable figures, per-component metric choice enforced on the data, `comparison` section, unsaved preview (`POST /report-shares/draft`), saved layouts (`report_layouts`, additive migration) | Built in the shared-boards change — IMPLEMENTED_NOT_VERIFIED |
| Sales intelligence: conversion, qualification rate, quality, cost per lead and per opportunity, first-contact speed, sales cycle, revenue and average deal, by source / campaign / person, loss reasons, and the measured share of work done by automation (events, people and follow-up tasks kept apart; time saved an estimate with its per-action minutes stated). One code path (`App\Domain\Sales\SalesIntelligence` under `SalesFilters`); the analytics tab (`/reports?tab=intel`), live and saved reports (four registered sections: `sales_intel`, `sales_breakdown`, `loss_reasons`, `automation_share`) and the weekly and monthly executive e-mails read it. Money is withheld on the server; imported history is out of the speed and cycle figures; an unknown figure is null | Built (`feat/sales-analytics-automation-share`) — IMPLEMENTED_NOT_VERIFIED: proven by `SalesIntelligenceTest` on PostgreSQL and by Vitest, not seen in a browser or on production data |

| LinkedIn leads over the approved account (`feat/ad-platform-linkedin-leads`): Lead Sync request as documented (`leadFormResponses`, `owner` finder, URN query, Rest.li and version headers, paging, since-last-pull window), answers read through the form definition with a shape-based fallback, borrowed token (item 12 below), the `r_marketing_leadgen_automation` scope requested only when the console says Lead Sync is approved (`linkedin.lead_sync`). `leadNotifications` webhooks are not built | Built — IMPLEMENTED_NOT_VERIFIED — AWAITING_CREDENTIALS; `LinkedInLeadSyncTest`. LinkedIn's form-definition and paging shapes are read from its docs, not seen live |

| Snapchat leads by signed webhook (`feat/ad-platform-snap-webhook`): Snapchat documents no call that lists leads, so the invented pull was removed; a form is registered through the approved connection (`POST /ad-connections/snapchat/lead-webhook`), each delivery is verified by HMAC-SHA256 over `t.body` with the per-form secret (kept encrypted), taken once per lead id, phone formats collapse to one lead | Built — IMPLEMENTED_NOT_VERIFIED — AWAITING_CREDENTIALS; `SnapchatLeadWebhookTest`. Snapchat's exact reply shape for the secret and the header casing are read from its docs, not seen live |

| Ad token lifecycle (`feat/ad-platform-token-lifecycle`): Snapchat and LinkedIn access tokens renewed ahead of expiry by `leadflow:refresh-ad-tokens` (every ten minutes), a rotated refresh token replaces the old one, a refused refresh flags `needs_reconnect` (connection card, health report, one alert a day), a platform that is only down flags nothing. TikTok's advertiser token has no refresh grant | Built — IMPLEMENTED_NOT_VERIFIED — AWAITING_CREDENTIALS; proven with faked platforms by `AdTokenLifecycleTest` |

| Data repair centre (`feat/data-repair-centre`): one board on the data-quality screen with a card per historical problem (campaign attribution from stored evidence, duplicate phones merged through `LeadMerger`, leads stuck against their own timeline, messages stuck sending/pending, hand-offs a counter skips) plus a counter-vs-list parity probe. Preview shows the exact rows and before/after and writes nothing; apply is for people who may merge (`LeadPolicy::repair`), recomputed at the press, tenant-scoped, guarded per field (a row edited since is left alone), at most 40 per call; every repair is a `data_repairs` row holding the previous values, audited, undone by one press for 30 days (a merge returns the duplicate and its history). Provider payloads are never written; a lost lead with no reason is shown as needing a person and never filled; stuck messages are marked failed, never re-sent. Not undoable: waiting automated steps a merge cancelled, and campaign rows the resolver created (reported in the record) | Built — IMPLEMENTED_NOT_VERIFIED: proven by `DataRepairCentreTest` on PostgreSQL and Vitest, not seen in a browser or on production data. Additive migration |

| X leads (`feat/ad-platform-x-leads`): X does have lead gen cards, read through the Ads API's asynchronous leads export (form list, export job per form and window, poll, download; admins only; OAuth 1.0a keys of the workspace, no OAuth 2.0 and no refresh in the Ads API). A pull starts or collects one job per form per round and never waits; windows never overlap. No webhook exists. The matrix no longer says X has no lead forms | Built — IMPLEMENTED_NOT_VERIFIED — AWAITING_CREDENTIALS (the workspace's own keys); `XLeadExportTest`. The exported rows' columns are not documented by X; form field keys are assumed |

## Gaps, in order of value

1. Historical lead import: built (lead-history change). A progress figure while it runs is left. (S)
2. A clear "reconnect" state on the source itself (the expiry alert is built in the sync-resilience change). (S)
3. Sync history, next-update time and a reconnect state: built (sync-history change). Per-source "update now" is left. (S)
4. Choosing ad accounts and updating a platform now: built (account-choice change). An approved Meta account now reads every form of its pages, so there is no form to choose or type (#341).
5. Shared retry for platform reads that answer 429/502/503: built (platform-retry change). (S)
6. MCP: OAuth for clients built (#340). Ad-change proposals from the client: built (always wait for a person). No MCP client. (L)
7. Saudi white wording with a forbidden-terms test, and labelled, collapsible menu sections: built (saudi-wording change). Page tabs are left. (S)
8. Agent memory: built. Skills, as a notion, do not exist in either product.
9. A visual pass over home, leads, conversations and reports, checked on phone, Safari, Firefox and Edge. (L)
10. Report file attached to a scheduled email: conflicts with "the email carries the link, never the numbers"; needs the
    owner's decision.
11. Lead counts: the rules are in `LeadCounters` (open, hot, awaiting_contact, uncontacted, overdue, needs_follow_up,
    needs_human, priority, unassigned, replied, wrong_fit, attention). Left: the automation centre's cards count
    action-log events, not leads, and the Today strip counts follow-up tasks, not leads; both are labelled as such and
    link to their own lists. (S)

## Shared boards: what is not migrated yet

The drivers tab (response speed and score) moved to the ring and ranked board in `feat/reports-drivers-board`: leads, won and win rate switch in one component; the rate never feeds the ring (`additive: false`). `IMPLEMENTED_NOT_VERIFIED`.

Reports tabs team, quality and marketing-sales moved to the boards in `feat/reports-boards-legacy` (2026-12-23, below);
the shared team section too. Still on the older charts or plain tables: campaigns (table), platforms
(the lost-reasons tab moved to the ring + ranked board, `IMPLEMENTED_NOT_VERIFIED`:
unit-tested, not seen in a browser); the manager command centre and ops home on the dashboard; the
campaign-revenue panel; tracking hub funnels. The `/integrations` skeleton that stays under the first card was reported
live and is not investigated here. Reports and the dashboard now both open on the last 30 days; the backend lead
counters are being unified by another change, so a remaining difference between the two screens is a backend one.
12a. Ad connection cards (`feat/ad-platform-ui-cards`): one reconnect action in one state colour with the last renewal in its tooltip (`reconnect.renewed_at`, kept by the token lifecycle and by a new approval); Snapchat lead forms picked as chips, the signed address with copy, the per-form secret returned by the register call once and held in memory only, delivery per form (`GET /ad-connections/snapchat/lead-webhook`, counted from signed deliveries, a dash before the first); a lead-intake chip on TikTok, Snapchat, LinkedIn and X cards from the same health row the integrations list reads. LinkedIn `leadNotifications` receiver: not built here (see the pull request). IMPLEMENTED_NOT_VERIFIED: faked providers only, not seen on production.
12. Integrations: LinkedIn leads now borrow the approval's token too; no platform app has been tried with a
    real account, so no capability reads `LIVE_VERIFIED`; the console cannot test a TikTok app. (M)
13. Messaging, what is left: Meta approval is recorded by a person (there is no call to Meta or WSLA that lists template status
    back, so nothing syncs it); the library's WhatsApp texts have to be registered and approved at Meta by the workspace; email
    "delivered" has no provider receipt (only bounces) and "read" is an open pixel, an indication; replies are counted within 7
    days of sending on the same channel; failures written before a code existed are grouped from their wording. Not tried with a real
    WhatsApp provider or mailbox. (M)

14. Mailbox (Gmail and Outlook per workspace): OAuth with PKCE and signed state, encrypted tokens renewed ahead of expiry under a lock,
    `needs reconnect` marking, sending through the Gmail API and Microsoft Graph as the workspace's address, replies read every five
    minutes into the lead (matched by sender within the workspace only, keyed by the provider's message id), a health row and a tile.
    `AWAITING_CREDENTIALS`: the platform owner enters the apps' ids and secrets in the console (group Gmail and Outlook) and registers
    the two return addresses shown there. Limits: Gmail's scopes are restricted and need Google's app review beyond 100 users; Graph
    sends MIME and answers 202 with no id, so the Message-ID is ours. Follow-up: a hard bounce notice read from the mailbox is
    recorded against the email it names (else the latest one this mailbox sent that address in a week) and its lead, inside the
    workspace only, never answered or resent; a workspace has one shared mailbox and each person may add their own (connecting a
    second of the same kind replaces the first of that kind), the sender picks the mailbox with chips and the default is their own,
    then the workspace's; the thread shows a delivery line per email and the mailbox it went through; the tile carries a health
    strip (token, last read, replies and bounces today). A notice is trusted only if it names an email this workspace sent or this
    mailbox sent that address recently; a forged notice cannot mark an address we never wrote to. `IMPLEMENTED_NOT_VERIFIED`: tested
    against faked HTTP only. (M)

## Sales intelligence: what is not done

- Shared reports have no owner filter (the share form has none); the analytics tab does. A person's row never carries a cost: ad spend belongs to a campaign.
- Campaign cost is matched to a lead's campaign by platform and name; a campaign the ad account lists under another name has no cost row, not a guessed one. The ad-account table keeps its first 30 campaigns.
- The digest e-mails carry conversion, first-contact speed, sales cycle, automation share and time saved; cost per opportunity stays on the screens (the digests already carry cost per lead).
- `exec_automation` and the older `automation` section still count their own way (message split, success rate); `automation_share` is the one that follows the Automation centre's definitions, and its test pins the two together.
- Not looked at in a browser, in Safari/Firefox/Edge, or on a phone yet.

### 2026-12-20 — reports gallery and form preview (`feat/campaignshub-parity-batch`)

- Reports → live link tab: an empty list is now a gallery of ready reports; one tap makes a live link (copied) or a saved copy, or opens the draft preview; "build your own" still opens the builder. `IMPLEMENTED_NOT_VERIFIED` (Vitest only, not seen on production).
- Forms list: every form, published or not, has a preview button that opens the builder on its preview pane (`?pane=preview`).
- Frontend only: no query, route or policy changed, so no tenant-isolation test applies.
- Still open: compact icon actions on share cards, sources and agents pages (sources need ad-platform apps registered by the owner; agents need an AI key), the journey rule's failures.

### 2026-12-20 — share cards, compact actions (`feat/share-cards-compact`)

- Report link cards: copy, edit, preview and email stay as labelled buttons; schedule, analytics, regenerate, pause/resume, duplicate, saved copy, archive, revoke and delete are icon buttons with a name on hover and for screen readers. Same handlers and test ids. `IMPLEMENTED_NOT_VERIFIED`. Frontend only, no tenant-isolation test applies.

### 2026-12-23 — Home redesign (`feat/radical-home`)

- Home order is now: what is waiting on you (one-press rows and a labelled start button), six KPI tiles with change against the previous period, where leads come from (sources, and campaigns for report readers), lead flow, who to start with; then today, ops pulse, journey, insights, manager and operations home. Neutral surface instead of the dark green card. Frontend only, existing endpoints, test ids kept. `IMPLEMENTED_NOT_VERIFIED` until e2e (balance, dashboard, command-center, operations-home) passes in CI and it is seen in a browser.

### 2026-12-20 — Reports platforms tab on the ring and ranked board (`feat/reports-platforms-board`)

- Reports → Platforms: the grouped bars become the shared ring and ranked board (platform share, switchable measure: leads, qualified, appointments, won). The Dashboard keeps its own platform chart. Frontend only; `IMPLEMENTED_NOT_VERIFIED`.
### 2026-12-23 — agents the workspace writes (`feat/radical-agents`)

- Gap vs CampaignsHub: Mohtam's agents were a fixed set (chat + eight built-in routines). A workspace can now write its own: name, job in its own words, tools from a **server-side whitelist** (reads only: performance, campaigns, analysis, client rules, creatives review, lead quality), trigger (by hand, schedule hourly/daily/weekly, or condition: serious problem / quality drop / spend spike) and mode (recommend only, or automatic with limits).
- Guardrails held by the server (`CustomAgentGuardrails`, `CustomAgentRunner`): whitelist (a model asking for `propose_action` is refused), at most 5 agents, 6 runs a day each, an automatic agent needs the analysis tool and only files proposals through the gateway (they wait for a person; nothing reaches an ad account, a customer or a budget), a paused agent never runs even by hand, a repeat finding is not announced twice a day (dedupe by digest + `AlertGate`), only administrators write (`CustomAgentPolicy`). Every run is a row (`custom_agent_runs`): trigger, outcome (done / quiet / repeat / skipped with reason / failed), tools, findings, proposals, engine (AI or rules), and the model's note.
- Agents page: new "My agents" tab (cards with pause / resume / run now / edit / delete, run log beside them). Without an AI key the agent still runs from rules and says so. Additive migration `2026_12_23_100000_create_custom_agents`; scheduler `leadflow:run-custom-agents` every five minutes.
- Proof: `CustomAgentsTest` (tenant isolation: `test_another_company_cannot_see_change_pause_run_or_delete_an_agent`), `CustomAgentsPanel.test.tsx`. `IMPLEMENTED_NOT_VERIFIED` on production; not tried with a real AI key. Event triggers (a new lead, a call) and per-agent memory beyond its last three notes are not built.
### 2026-12-20 — agents page picker (`feat/agents-tiles`)

- Agents: the plain name list becomes icon tiles, each with a one-line role (orchestrator, campaigns, analyst, creative, leads, reports). Same test ids. Frontend only. `IMPLEMENTED_NOT_VERIFIED`.
- Without an AI key the agents still answer from rules and say so; adding a key is the owner's step (Agents → add key).
- Read on production 2026-12-20 (Automation → why they failed): all 281 failed steps in the period are platform-mail login failures (`MAIL_PASSWORD`), an owner-only fix, not a code defect. The success ring leaves set-up gaps out on purpose and says so.
### 2026-12-20 — sheet rows dated long ago are history (`fix/sla-excludes-imported`)

- Cause of the dashboard counting weeks-old sheet leads as past the 30-minute first-contact target: the Google Sheets importer dropped the row's own date, so every row became "created now" and was never marked history. The ad-platform puller already filed leads older than 7 days as history; the sheet importer now does the same (unreadable, empty or future dates stay live).
- Effect: new rows dated more than 7 days back are dated by the sheet, kept out of response-time and first-contact measures, and do not start the welcome journey. Rows already in the database are not changed.
- Tests: `ASheetIsALeadSourceTest` (history vs fresh vs undated); the revenue-chain fixture row now carries a recent date. No query, route or policy changed; tenant isolation unaffected. `IMPLEMENTED_NOT_VERIFIED`.

### 2026-12-20 — live and saved filter on report links (`feat/share-kind-chips`)

- Reports → live link tab: when the list holds both live links and saved copies, option chips (All / Live links / Saved, each with its count) split them, so a saved report is one tap away. No chips when only one kind exists. Frontend only; `IMPLEMENTED_NOT_VERIFIED`.

- 2026-12-20: Campaigns and Creatives filters (period, platform) are option chips, not dropdowns. IMPLEMENTED_NOT_VERIFIED.
- 2026-12-20: Partners filters (type, period) are option chips. IMPLEMENTED_NOT_VERIFIED.
- 2026-12-20: Reports quality tab: the "real customers" bars became the shared ring and ranked board (qualified, leads, won, revenue; the qualified rate never feeds the ring). Funnel, ranking and table kept with their test ids. IMPLEMENTED_NOT_VERIFIED.

- 2026-12-20: Reports > Campaigns tab now draws campaigns on the shared ring + ranked board (`CampaignsBoard`): switchable metrics, spend/revenue offered only when entered (absent is never zero). Matrix and table unchanged. `IMPLEMENTED_NOT_VERIFIED`: unit test only, E2E in CI.

- 2026-12-20: Leads filters (status, temperature, platform, project, owner, tag, follow-up) are clickable chips, no dropdowns; e2e specs `leads.spec.ts` and `lead-filters.spec.ts` click the chips. `IMPLEMENTED_NOT_VERIFIED` until E2E is green.

- 2026-12-20: Follow-up completion dialog (outcome, next follow-up) uses option chips, no dropdowns; `follow-ups.spec.ts` clicks the chip. `IMPLEMENTED_NOT_VERIFIED` until E2E is green.

- 2026-12-21: Project form (company, status) uses option chips; `holding.spec.ts` still finds `project-company`. `IMPLEMENTED_NOT_VERIFIED` until E2E is green.

- 2026-12-21: Migration `2026_12_21_100000` marks leads dated more than 7 days before their own "created" activity as imported history, so old sheet imports stop counting as late first contact (the 47-day rows). One flag, nothing deleted. `IMPLEMENTED_NOT_VERIFIED`: tested locally, not run on production.
- 2026-12-21: Settings (language, assignment mode, assignment strategy, custom-field type) use option chips; the long timezone list stays a select. `IMPLEMENTED_NOT_VERIFIED` until E2E is green.

- 2026-12-21: Audit period, Pipeline lost reason and Access (role base, layer, interface role) use option chips; `access.spec.ts` and `pipeline.spec.ts` click the chips. `IMPLEMENTED_NOT_VERIFIED` until E2E is green.

- 2026-12-21: Tracking period uses option chips; the tracking wizard, Users role and Integrations selects are next, with their e2e specs (tracking-hub, roles) updated in the same change. `IMPLEMENTED_NOT_VERIFIED`.

- 2026-12-21: CSV import project choice uses option chips (column mapping stays a select per header). `IMPLEMENTED_NOT_VERIFIED`.

- 2026-12-21: Email campaigns (Emails > Campaigns): a saved email goes to an audience chosen by status; the audience excludes opt-outs, bounces and old imports; nothing is written until a person approves the count they saw; sends are spread out 3 s apart. `IMPLEMENTED_NOT_VERIFIED`: tested with the fake mailer, not sent from production. Not yet: WhatsApp campaigns, project/source chips, scheduled start, per-campaign delivery results.

- 2026-12-21: Email gallery tab: four branded layouts (welcome, follow-up, appointment, thank-you) in Arabic and English, each in its own colour, copied into the workspace as switched-off drafts. Campaign audience now narrows by source and project chips, and a finished campaign reports what became of its own emails (new nullable `lead_messages.message_campaign_id`). Built on #386. `IMPLEMENTED_NOT_VERIFIED`: tested with the fake mailer; the e2e spec was written, not run locally.
- 2026-12-21: The rule builder uses option chips instead of lists for every short fixed choice (all/any match, schedule frequency and weekday, notify audience, temperature, hand-off reason, file delivery and channel, assignment strategy), and the scoring project is chips too. Longer lists (field, operator, template, hour, assignee) remain selects. `IMPLEMENTED_NOT_VERIFIED`: unit-tested, not yet seen on production.
- 2026-12-21: Live and saved report links (and their previews) open as a page and can be read as slides, one section at a time with next/previous, a counter and arrow keys; print keeps the whole page. Option chips, no tab bar. Frontend only. `IMPLEMENTED_NOT_VERIFIED`: Vitest `SharedReportSlides.test.tsx`; no e2e yet. Show/hide, reorder, per-figure choice, templates, draft preview and server-side hiding already existed and are unchanged.

- 2026-12-21: Shared report: platform chips (the server narrows, only within what the owner allows; never saved), a saved per-report default view (page or slides, `report_shares.default_view`, migration `2026_12_21_110000`), and a slides e2e spec. Built on #385. `IMPLEMENTED_NOT_VERIFIED`: backend and Vitest run locally, the e2e spec was written but not run here.
- 2026-12-21: The integrations capability matrix read "no conversion adapter" for Snapchat, Google Ads, LinkedIn and X although all four exporters exist; the conversions column now follows the exporter registry so it cannot drift. New `ConversionDestinationsTest` sends a won lead to Snapchat, TikTok and LinkedIn with fake HTTP (no real customer, no identifier in clear) and proves another workspace's keys are never used. `IMPLEMENTED_NOT_VERIFIED`: no real platform account tried. Google Ads and X exporters are not exercised by a send test yet (they mint tokens / sign OAuth 1.0a).

- **Automation flow view (`feat/flow-builder`)** — `IMPLEMENTED_NOT_VERIFIED`. The rule editor gets a form/flow chip toggle. The flow
  draws trigger → conditions → actions → else as connected cards; steps are added, removed and reordered by chips and buttons, delay
  and action type are chips, and it edits the same state as the form so the saved payload is identical (Vitest compares them). A saved
  rule shows the existing 7/30-day simulation (of the saved version). Left: long selects inside a step's detail (template, field value,
  assignee), no drag on the canvas, condition groups are edited in the form view.
- 2026-12-21: Platform subscription filter and language, plan and billing cycle, campaign period, lost-reason dialog, form-builder matrix mode and mapping group, and question rule effect use chips; e2e specs follow. Left as selects: Users role (disabled for self) and partner, currency, timezone, field type, the long lists. `IMPLEMENTED_NOT_VERIFIED`.

- **Option chips, second sweep (2026-12-21).** Qualification form (purpose, timeline, payment, financing, transaction, channel, reservation, appointment), project files (kind, language), appointment duration and the sheet-mapping choices are chips, not lists. Left as lists on purpose: data-driven ones (message templates, sheet tabs, projects, people, replacement creative). Agents page: thread titles, suggestions and tool lines clip with a hover title, long unbroken words wrap, the "no key" explanation is an icon with a tooltip. `IMPLEMENTED_NOT_VERIFIED` on production.
- 2026-12-21: Email campaigns can start later. Approval takes a start chosen by chips (now, today 6 PM while it is still ahead, tomorrow 9 AM, or a picked time), checked on the server to be 2 minutes to 31 days ahead, and still bound to the audience count the person saw. The campaign shows as Scheduled with its time and can be cancelled until it starts; the existing job runs it from a delayed dispatch, and `leadflow:sweep-campaigns` (every five minutes) starts one whose delayed job was lost. Migration `2026_12_21_120000` adds `scheduled_at`. Open and click rates: the email pipeline records neither (no tracking pixel or tracked links), so the campaign shows "—" with a tooltip saying so, never zero; building real tracking is the open item. `MessageCampaignTest` proves another workspace cannot see, cancel or sweep a scheduled campaign. Not done: an e2e spec (the e2e queue is synchronous, so a delayed campaign would send at once there).
- 2026-12-23: Notification centre (`/notifications`, linked from the bell): the person's own notifications paged and filtered by unread, importance, kind and text, each opening its lead or page, mark read/unread, mark-all-read scoped to the filter on screen; a Settings tab embeds the existing per-kind channel, mode, digest, WhatsApp and quiet-hour choices. New server-enforced "pause alerts" (1h, 4h, until 8am tomorrow): emails and WhatsApp wait, the bell still fills, critical alerts still arrive (stored in `users.notification_prefs`, no migration). Quiet hours for email already held ordinary emails on the server and are now proven by a test. Tests: `NotificationCentreTest` (isolation: `test_nobody_reads_counts_or_changes_somebody_elses_notifications`), `Notifications.test.tsx`. `IMPLEMENTED_NOT_VERIFIED`: no e2e spec, not seen on production.

### 2026-12-23 — report export and layout library (`feat/radical-reports`)

- Every report link card (live or frozen copy) downloads as CSV or Excel: `GET /report-shares/{uuid}/export?format=csv|xlsx`. The file is the flattened payload of the same build the preview uses (`App\Domain\Reports\ReportExport`: section, item, figure, value), so sections withheld from the viewer are never in it; a frozen copy exports its frozen figures. Policy `ReportSharePolicy@view`, tenant-scoped query, audited as `report_share.exported`. Uses `CsvWriter` (formula-safe) and `XlsxWriter` (Arabic opens right-to-left).
- Saved layouts can be renamed (`PATCH /report-layouts/{uuid}`) and copied (`POST /report-layouts/{uuid}/duplicate`) from the builder; both audited, no migration.
- Tests: `ReportExportAndLayoutLibraryTest` (tenant isolation: another workspace gets 404 on export, rename and copy), `ShareExportAndLayouts.test.tsx`. `IMPLEMENTED_NOT_VERIFIED`: not seen in a browser or on production; the XLSX was asserted by headers, not opened in Excel.
- Left: export column labels are the report's own figure keys (not translated per figure); a scheduled email still carries only the link (gap 10 stands).


- 2026-12-23: Leads bulk actions. Tick leads on the list (or the whole page) and a bar offers assign, move stage, set temperature, add/remove tags and delete: `POST /leads/bulk` (`LeadBulkController`, up to 200 ids, throttled). Each lead goes through its own policy (`assign` for hand-over, `update` for the rest, `delete` for admins only) and the same stage logic as the lead page — extracted into `App\Domain\Leads\StageChanger`, now used by both `changeStatus` and the bulk call, so a loss still needs its reason, a won/lost stamp, score, history rows and the announced event are identical. A lead the person cannot see or touch is reported as skipped (`not_found`, `forbidden`), never changed and never confirmed to exist; deleting needs `confirm: true` and stays a soft delete; one audit row per batch. Tests: `LeadBulkActionsTest` (isolation: `test_another_company_cannot_touch_or_learn_of_these_leads_in_bulk`), `BulkBar.test.tsx`. `IMPLEMENTED_NOT_VERIFIED`: no e2e spec, not seen in a browser or on production. Not built: "select every lead matching the filter" beyond the 200-per-batch page selection; export of the ticked leads.

### 2026-12-23 — scheduled report emails can carry the figures as a file (`feat/reports-schedule-attachments`)

- Item 10 above ("report file attached to a scheduled email") was waiting on the owner. Built as strictly opt-in, so the default is unchanged (link only): a schedule may choose Excel or CSV. The file is never stored; the delivery keeps a pointer (`email_deliveries.attachment`) and `ReportAttachment` builds it at send time inside the report's workspace from the same payload a link holder reads. A report with a password cannot be attached (the schedule is refused, and the builder returns nothing), a closed report yields no file, and another workspace's report id builds nothing. SMTP (platform and workspace), SES, Resend and the log provider carry attachments. PDF is not offered: the server has no PDF writer; the page's print-to-PDF stays. Additive migration `2026_12_23_160000`.
- Proof: `ReportScheduleAttachmentTest` (includes `test_a_file_is_never_built_for_another_workspaces_report`). `IMPLEMENTED_NOT_VERIFIED`: no real mailbox received a file; platform mail still fails authentication (owner).

### 2026-12-23 — download from a shared report link (`feat/reports-link-download`)

- Gap: a person holding a live or saved report link could read and print it, but not take the figures away as a file; the team's own export existed only behind login. Now each link has an owner switch "allow download" (off by default; also on saved copies), and the reader gets Excel and CSV chips on the page. `GET /shared/reports/{token}/export` runs the exact gates of the page (unknown/revoked/archived 404, paused/expired 410, password 401 with the same throttle) then a 403 when the switch is off, and writes the payload the page itself reads, so withheld sections never appear. Downloads are counted (`report_shares.download_count`). Additive migration `2026_12_23_150000`.
- Proof: `SharedReportDownloadTest` (includes the link-never-reads-another-workspace case), `SharedReportSlides.test.tsx`. `IMPLEMENTED_NOT_VERIFIED`: not seen in a browser or on production.

### 2026-12-23 — legacy report tabs on the three boards (`feat/reports-boards-legacy`)

- Reports → team, quality and marketing-sales each read as the funnel (overall rate, biggest leak, cost per stage when spend exists), the ring + ranked list in one component (chips switch the measure; costs, rates and returns never feed the ring) and this period against the one before (second request over `previousRange`; no before for an open-ended period). The quality table became chips of the same board; the marketing group cards and source list became boards; `TeamComparisonChart` and the team table are gone, not kept. Response time is not ranked on the team board (a ranking would put the slowest first); the per-person cards keep it.
- Shared report: the `team` section is now a registered component (`ReportTemplates::COMPONENTS['team']`, figures: leads, contacted, qualified, interested, visits, reservations, won, response_minutes, score). The owner can choose its figures in the builder and the server drops the rest from the response (`LiveReport::team` through `narrow`). On the page it is the same ring + ranked board; averages (response, score, cost, return) are not additive.
- Tests: `ReportBoardsTest::test_the_team_board_carries_only_the_figures_chosen…` (and `ReportFiltersTest` "another workspaces leads are never counted" for isolation; no new endpoint), Vitest `TeamBoard`, `MarketingSalesTab`, `QualityTab`, `ReportSections`; e2e specs updated (campaigns, source-quality, charts), not run locally. `IMPLEMENTED_NOT_VERIFIED`.
- Left: the three tabs still read three different endpoints (`/reports/sales-team`, `/reports/quality`, `/reports/marketing-sales`), each counting through its own builder; unifying them on one `LeadFunnel` source is backend work not done here. Campaigns and platforms tabs remain as listed above.

### 2026-12-23 — scheduled report emails can carry the figures as a file (`feat/reports-schedule-attachments`)

- Item 10 above ("report file attached to a scheduled email") was waiting on the owner. Built as strictly opt-in, so the default is unchanged (link only): a schedule may choose Excel or CSV. The file is never stored; the delivery keeps a pointer (`email_deliveries.attachment`) and `ReportAttachment` builds it at send time inside the report's workspace from the same payload a link holder reads. A report with a password cannot be attached (the schedule is refused, and the builder returns nothing), a closed report yields no file, and another workspace's report id builds nothing. SMTP (platform and workspace), SES, Resend and the log provider carry attachments. PDF is not offered: the server has no PDF writer; the page's print-to-PDF stays. Additive migration `2026_12_23_160000`.
- Proof: `ReportScheduleAttachmentTest` (includes `test_a_file_is_never_built_for_another_workspaces_report`). `IMPLEMENTED_NOT_VERIFIED`: no real mailbox received a file; platform mail still fails authentication (owner).

- Home (dashboard) is one board: `HomeBoard` replaces the KPI strip, the command centre, today's row, the ops answers and the manager's tiles. Each figure once, from the dashboard payload (LeadCounters rules), each tile opening its list; funnel with biggest leak and cost per stage where spend exists, response gauge, work queue, sources ring, flow, and a team/automation view for report readers. Frontend only; `IMPLEMENTED_NOT_VERIFIED` until CI e2e passes and it is seen in a browser.

- 2026-12-23: Platform console queue board (`IMPLEMENTED_NOT_VERIFIED`, not live-checked). A new Queues tab in the console shows queue depth with the age of the oldest waiting job and every failing job class: a bar per hour for the last day, a mark for how fresh the failure is, and a drill into the last reasons. The server side is `GET /super-admin/queue-health` (platform owner only; a workspace, admin included, gets 404). It reads `failed_jobs` without ever selecting the payload, returns only the class short name, queue, counts, times and a reason cleaned of addresses, numbers, tokens, URL queries and paths (`App\Support\JobFailures::clean`), and reads depth from Redis, where an unreadable queue is `null` and shows "—", never zero. `QueueHealthBoardTest` proves a workspace cannot reach it and that a payload's details do not leave the server. Not done: Horizon supervisor status on the board (the readiness center already shows it).
- 2026-12-23: Leads bulk actions. Tick leads on the list (or the whole page) and a bar offers assign, move stage, set temperature, add/remove tags and delete: `POST /leads/bulk` (`LeadBulkController`, up to 200 ids, throttled). Each lead goes through its own policy (`assign` for hand-over, `update` for the rest, `delete` for admins only) and the same stage logic as the lead page — extracted into `App\Domain\Leads\StageChanger`, now used by both `changeStatus` and the bulk call, so a loss still needs its reason, a won/lost stamp, score, history rows and the announced event are identical. A lead the person cannot see or touch is reported as skipped (`not_found`, `forbidden`), never changed and never confirmed to exist; deleting needs `confirm: true` and stays a soft delete; one audit row per batch. Tests: `LeadBulkActionsTest` (isolation: `test_another_company_cannot_touch_or_learn_of_these_leads_in_bulk`), `BulkBar.test.tsx`. `IMPLEMENTED_NOT_VERIFIED`: no e2e spec, not seen in a browser or on production. 
- 2026-12-23 (follow-up, `feat/leads-bulk-all`): the two things left are built. "Select every lead matching the filters": a chip appears once the whole page is ticked and more match (`BULK_FILTER_MAX` = 5000); `POST /leads/bulk` with `select: "filter"` and the list's own filters resolves them through `LeadQueryBuilder` (tenant, company, project and ownership limits) *at the press*, freezes the ids in `lead_bulk_operations` (additive migration `2026_12_23_200000`; ids and counts only, no names), and `RunLeadBulkOperation` applies the action in chunks of 50 through the same `BulkLeadActions` as the page (policy, stage logic, history), under `ActingScope`. Progress is polled at `GET /leads/bulk/{id}` (owner only); a lost needs a reason and an existing one, delete needs `confirm`, at most 2 unfinished runs per person, one `lead.bulk` live nudge per action instead of one per lead. Export of the ticked leads: the bar's export sends `filters.ids` to `POST /exports` (CSV or XLSX in the background, `CsvWriter`/`XlsxWriter` formula-safe, an empty or foreign id list never falls back to "everything"). Audit fixes found while reading: the list had no custom-field filter at all (now `cf[key]` by the field's own type, `GET /leads/custom-fields`, choice and yes/no chips; number, date and text are API-only), merging a lead into itself answered 500 (now 422) and left other open screens and the merging person's lists showing the retired record. Tests: `LeadBulkByFilterTest` (another company's ids, filters and custom fields never match), `BulkBar.test.tsx`, `LeadFilters.test.tsx`, `DuplicatesBanner.test.tsx`. `IMPLEMENTED_NOT_VERIFIED`: not seen in a browser or on production, no e2e spec; the background run was proven on the sync queue, not on Horizon.


- 2026-12-23: Every queued job now ends a final failure somewhere a person can see it (`IMPLEMENTED_NOT_VERIFIED`). 19 jobs gained `failed()`: a message stuck "pending" (WhatsApp retry, email) is marked failed with a reason; an export or a campaign whose worker died stops saying running or sending; a lost Meta lead is recorded on the connection with its id at Meta and the admins are alerted (new `lead_intake_failed` notification); sheet sync, ad sync, history import and the sheet mirror write the reason on their own row. Each also writes one `job.failed` row in that company's audit trail with the job name and a cleaned reason, never the payload (`JobFailures`). `QueueHeartbeat` is exempt on purpose: a missed pulse is the signal. `JobFailedHandlersTest` fails the build for any new queued job without `failed()`.
