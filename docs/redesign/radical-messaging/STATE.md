# M6 messaging lane — resume state

Branch family: `feat/radical2-messaging*`. Status words per CLAUDE.md; nothing here is LIVE_VERIFIED.

## Merged
- #591 communications centre (decision cards, approvals queue, card-logic conversations) — merged into develop.

## Open (this branch)
- Slice 2: inbox desktop split (list | thread | context), phone list -> thread -> context flow, send-state chips
  (queued/accepted/delivered/read/failed/unknown; unknown is never resent), shared `BoardCard` for centre + approvals,
  tests for every new board. Screenshots in this folder (390 and 1440, fixtures labelled `(fixture)`).

## Next
1. WhatsApp channel centre + template library over #578-#583 (reuse ChannelStateStrip / WhatsappTemplatesPanel), WhatsApp campaign funnel (unknown stays unknown, link clicks are not messages).
2. Email performance board + mailbox status in the delivery tab; campaign builder and approval-gated sequences.
3. Notifications centre (works without SMTP/WhatsApp).

## How to take screenshots here
System chromium: `/usr/bin/google-chrome` with `--no-sandbox --disable-dev-shm-usage --disable-gpu`, playwright-core `executablePath`;
own DB, `php artisan serve --port 87xx`, `VITE_PROXY_TARGET=... npx vite --port 58xx`; one viewport per browser launch (the machine is short of memory).

## Update
- Slice 2 open as PR #624 (head f582b116): inbox split, context panel, send-state chips, BoardCard migration.
- Not started: slice 3 (WhatsApp centre, template library view, WhatsApp funnel), slice 4 (email performance board, mailbox status, approval-gated campaign builder), slice 5 (notifications centre).
- /tmp/heavy.lock was held by a leaked vite child of another lane's links_shots.sh, so queued jobs never started; one job ran unlocked while load was ~0.

## Update 2
- #626 (slice 3, base feat/radical2-messaging): WhatsApp centre tab + `/communications/funnel` + ChannelFunnelBoard. Backend ChannelFunnelTest 6 pass.
- #627 (slice 4, base slice 3): email performance + mailbox status in the delivery tab.
- #628 (slice 5, base slice 4): card-logic notification centre + channel truth chips. Funnel period passes from the delivery board (period prop) landed in this branch.
- Screenshots `after3-*` (390 and 1440): whatsapp tab, delivery tab, notifications, inbox. Fixture workspace, so funnels are empty and mailboxes are not connected.
- Not built: approval-gated multi-step sequences (needs a new table; prefix 2026_12_27_30), notification project filter, unified timeline with actions, smart strip with SLA/closed/approval counts and project/owner/period filters.

## Update 3
- #629 strip: "late" chip (past the 24h clock). #631: project and period filters on the inbox, project filter on notifications (read through the alert's lead, tenant scoped; foreign project id returns nothing).
- #634: follow-up steps on a campaign (max 3, delays 24/48/72/168h). The hourly command only writes DRAFT campaigns for people who did not answer; a person still approves each one. `CampaignFollowUpStepsTest` 6 pass.
- #635: unified timeline carries the team's actions (status changes, assignment); rows that mirror a message or note are left out; Actions chip count equals its list.
- #637: visual WhatsApp template gallery (phone previews, provider approval state) over the WhatsApp-only ready-made library.
- Screenshots `final-{light,dark,ltr}-inbox-<width>.png` (light 320/390/768/1440, dark and LTR 390/1440), fixture workspace. Order of the stack: #624, then #626-#629, #631, #634, #635, #637; each is based on the previous and moves after its base merges.
- Not done: nothing here is LIVE_VERIFIED; no real WhatsApp or email provider was used; the SLA and approval counts and the owner filter on the strip are not built.

## Update 4 (on develop; the whole #626-#637 chain is in develop)
- PR #656: owner chips on the inbox strip (managers; counts = list; foreign id lists nothing) and the sweep's touch-target fix (`btn btn-*` classes had no CSS; now the shared `buttonClasses`). SLA is the late chip, approvals the centre tab badge.
- Measured on the fixture workspace at 320/390/768/1440 light and 390/1440 dark: /inbox, /notifications, /emails have no interactive element under 24px and no sideways overflow. Screenshots `m6c-*`.
- Not done: read-only look at the real workspace (needs a signed-in session); nothing is LIVE_VERIFIED.

## Update 5 (stress and states; branch feat/radical2-messaging-m6d)
- Old-data stress on the fixture workspace: 2500 conversations (name a dash, 240-char names and subjects, no owner, 700 days old, failed sends), 1719 unread notifications, campaigns with 1,234,567 audience and a deactivated template. Inbox, notifications, emails and WhatsApp tabs at 320/390/1440: horizontal overflow 0, no interactive element under 24px, no ellipsis without a title. API answers in about 0.1s for the list and counts.
- States 320/390 light and dark: empty, error, loading (`state-*.png`). The error state shows dashes on every chip, never zeros.
- A campaign cannot outlive a hard-deleted template (cascade); a deactivated one shows its name and the campaign list shows a dash when the relation is null.
- Matrix rows for /inbox, /emails, /notifications filled (`matrix-evidence.json`, regenerated `MATRIX.md`).
- Not done: real workspace read-only look, WebKit run, e2e locally; nothing LIVE_VERIFIED.

## Update 6
- `tab-{light,dark}-emails-tab-{studio,campaigns,library,gallery,log}-{320,390}.png` (full page, Arabic). Measured: overflow 0, no target under 24px, no ellipsis without a title (the studio template chips keep the title on the inner span, which the clip test pins; the measure flags the button but hover shows the full name).
- Email log: counts that did not arrive show a dash (were 0), rows with no subject/name/address show dashes; `EmailLog.test.tsx`.
- `RenderBoundary.test.tsx` also proves the menu stays alive when a page throws and the next page is not trapped.

## Update 7 — routes audit, SLA and approvals chips (feat/radical2-messaging-m6f, stacked on #680)

- Audit by reading the routes and the policies, with a server test each (`MessagingRoutesPermissionsTest`): test-send and campaign create/approve/cancel/steps/resend are refused for a person who only holds `automation.view`; `/integrations/whatsapp/*` is admin-only by policy (credentials), so it is NOT widened. The screens now say so (`NoAccessNote`) instead of an empty gap, and the write buttons (campaigns, test send) are disabled with the reason.
- New chips on the inbox strip: `soon` (waited half the late limit, not late yet; its own list, count equals list) and an approvals chip (managers only, opens the approvals tab).
- Found and fixed: the inbox pills used `--color-brand`/`--color-surface-2`/`--color-ink-2`, which do not exist, so the selected chip had no background (also the unread dot and the assign button). Now `--brand` / `--color-chrome-fill`.
- Screenshots `m6f-light-*-390/320.png`: overflow 0, no touch target under 24px.
- Status: IMPLEMENTED_NOT_VERIFIED. Not run: WebKit, E2E, a signed-in look at the real workspaces.

## Update 8 — unconnected channels, failure slices, /inbox vs /emails (feat/radical2-messaging-m6g, from develop)

- Automation no longer schedules or sends a WhatsApp step for a workspace with no connected WhatsApp: the step is skipped with the reason on the record (`Recovery::channelNotConnected`), and a lead automation has not reached goes to a person once. Sandbox (local/testing) still sends through the mock. Test: `AutomationUnconnectedChannelTest` (incl. another workspace's connection does not count).
- The centre's "did not arrive" card carries slices (reason, count, whose move) from the server; its one action goes to the fix of the biggest slice.
- `/inbox` is the people (conversations, approvals, WhatsApp state, delivery; with the decision board); `/emails` is the messages (saved messages, campaigns, log). A link to a tab at the other address redirects there. No duplicated board.
- Email replies: `InboundEmailRecorder` already stamped `first_response_at`; it now also stamps `first_contact_at` like WhatsApp. Test: `InboundEmailFirstResponseTest`. Not fixed: a reply the webhook cannot match to a sent email (no reply token, no matching headers) is still dropped as unmatched.
- Screenshots `m6g-light-*` at 320/390/768/1440: overflow 0, no touch target under 24px.
- Status: IMPLEMENTED_NOT_VERIFIED. M1 compact components not yet adopted in these screens.

## Update 9 — decision board on the M1 compact kit (feat/radical2-messaging-m6i)

The communications centre board no longer builds cards: asks are `CompactRow`s in one `CompactList` (state mark, name, what happened and what is required, figure, one action; failure slices inline), and what is fine is one `StatusStrip`. At 390 the board went from about 600px of cards to about 170px; overflow 0 at 390 and 1440. Screenshots `m6i-light-inbox-390/1440.png`. M1 files untouched. Not yet moved: notifications, delivery board, WhatsApp centre and the conversations strip. Status: IMPLEMENTED_NOT_VERIFIED.

## Update 10 — notifications, delivery, WhatsApp centre and message log on the M1 kit (feat/radical2-messaging-m6j, stacked on #729)

Moved to the compact kit, old tests rewritten: notifications list (`CompactList`/`CompactRow`, unread selected, open and mark-read inline), channel strip (`MetricStrip`), delivery by template (`CompactList`), WhatsApp connect (`StatusStrip`) and send rules (`CompactRow`s), message log (`SmartTable`, sortable, columns hide on narrow screens). Screenshots `m6j-*` at 320/390/768/1084/1280/1440/1920 (Arabic light) and English/dark at 390/1440 for /inbox, delivery, WhatsApp, log, notifications: overflow 0 on all; no target under 24px. No query changed; isolation is covered by the existing proofs.
Not done: the conversations strip (`ThreadCard` stays an intentional decision card), `ApprovalsBoard`/`MailboxStatus` still on `BoardCard`, and the WhatsApp tab's template list is still long (about 7400px at 390). Status: IMPLEMENTED_NOT_VERIFIED. Not run: WebKit, E2E, signed-in look at real workspaces.

## Update 11 — WhatsApp tab, approvals and mailbox status on the M1 kit (feat/radical2-messaging-m6k, stacked on #750)

The WhatsApp tab at 390 went from 7434px to 2664px (about 3.2 screens). Template library and the workspace's own templates are `CompactRow`s; the phone or mail preview and the add action open in a `DetailSheet`. `ApprovalsBoard` is one row per waiting send with approve and ignore in the row (nothing sends without that press; same server checks); `MailboxStatus` is rows plus a `StatusStrip` when none is connected. Before: `m6j-light-inbox-tab-whatsapp-390.png`; after: `m6k-light-inbox-tab-whatsapp-*` and `m6k-light-inbox-tab-approvals-*` (320/390/1440, overflow 0, no target under 24px). Not done: under 3 screens at 390 (the sandbox shows the provider-templates error block and the variable bar); no WebKit/E2E. IMPLEMENTED_NOT_VERIFIED.

## Update 13 (digest centre): one place for the summaries, a log, a ledger for alerts that last

- `DigestCentre` (setting, one nullable column from #865): which of the four summaries are on, the hour and time zone they go at, which roles may receive them, brief or full. `SendDigests` reads it; a workspace that never saves it sends what it always sent. Each email now opens its own page (the day: dashboard; the week and month: reports).
- `/emails?tab=digests` (admin): chips that save on the press, sent and failed counts, the log of each summary with its failure reason and a retry that sends once (the existing delivery retry; a second press is refused).
- `AlertLedger` over `alert_marks`: tell, stay quiet for the cooldown, remind, escalate once per episode, close on recovery (history kept under `alc:`). Wired to `ImportantAlerts::integrationFailure` (cooldown one day, escalation three days) and closed when a sheet sync completes (`integrationRecovered`).
- Not done: KPI choice per summary (the composer's figures are fixed), project scoping of a summary, WhatsApp sharing of a report (a send to a customer must wait for approval in Mohtam), recovery hooks beyond the sheet sync, alert ledger for the other alert kinds, separating connection health from failed-message history. Mail itself fails authentication until the owner rotates `MAIL_PASSWORD`; tests use the log provider and test recipients only.
- Status: IMPLEMENTED_NOT_VERIFIED. No real send, no screenshots, no signed-in look.

## Update 14 (digest figures): chosen from the registry, scoped to a project, previewed before saving

- Each summary can carry up to eight figures chosen from `KpiRegistry` (counts of leads and funnel steps, each equal to the list it opens), composed inside one project when the workspace chose it (it only narrows what the recipient may see). `POST /digest-centre/preview` composes a summary for the admin with draft choices, saving and sending nothing; an uncountable figure is a dash. A project of another workspace is refused (422).
- `EmailAlertsAndDigestsTest::test_a_lead_turning_hot_and_a_reservation_request_alert_the_owner_once`: red on a clean `origin/develop` here, green in CI. Root cause: PHP 8.3 locally, CI runs 8.4. `interest_refresh_failed: Cannot initialize readonly property LeadEvent::$lead from scope LeadSignal` (the interest engine, which raises `reservation_intent`, throws and is caught). Not an AlertLedger effect (`reservation_intent` still uses `AlertGate::once`). Owner of the fix: whoever owns `app/Events/LeadEvent.php`; on PHP 8.4 nothing is needed.
- Connection health apart from failed-message history already exists (`ChannelHealth`: `proven` after a later success, a reconnect sets a floor, older failures are counted apart); covered by `ChannelTruthTest`.
- Still not done: recovery hooks and the ledger for the other alert kinds (with M9), WhatsApp share of a report link as a proposal awaiting approval.

## Update 12 (m6n): nothing braced reaches a customer, failures show in one line, digests audited

- Last mile: `TemplateRenderer::scrub` runs on the final text in `EmailSender::send` (subject and body), `WhatsappSender::send`, `sendSaved` and `schedule`, so a rule, a sequence, an inbox reply or a rep's edit can never carry `{{...}}` out. Proof: `CommunicationJourneyTest` (WhatsApp and email leave clean; a send waiting for approval sends nothing, then once, and a second press sends nothing; another workspace gets 404 and nothing leaves).
- Failed reads: the WhatsApp centre no longer says "not connected" when the channels could not be read; the send rules, the channel funnel, the provider templates, the review queue and the library show one retry row (`LoadFailedStrip`) instead of a blank or a 220px error block. Test `SendFailureStates.test.tsx`.
- Phone: the library's values bar is one tap away instead of a standing block.
- Digests, read not built: daily, weekly (marketing, executive) and monthly (executive) emails exist (`SendDigests`, `DigestComposer`), chosen per person in `NotificationPrefs`, queued through `EmailDeliveries`. Missing against spec sections 8/9: one centre with recipients, role, project, time zone and metrics; a send log of success and failure per digest; the interactive report link inside; WhatsApp sharing; alert cooldown, escalation and close-on-recovery (`AlertGate` has none of these). Mail itself still fails authentication until the owner rotates `MAIL_PASSWORD`; inbound replies need `EMAIL_INBOUND_DOMAIN` and `EMAIL_INBOUND_SECRET`.
- Status: IMPLEMENTED_NOT_VERIFIED. No real send, no signed-in look, no screenshots in this batch.

## Update 15: alert batch 4, and a pending owner decision

A pull source whose reads fail or run late (the sync-health board's own rule and 30-minute threshold) is told once through
the alert ledger, louder after three days, and closed when it reads again. **Pending owner decision, not built:** an alert
for a source that is only quiet (`silent`, no leads for seven days). A quiet source can be a calm week, so it needs the
owner's rule (threshold, who hears it) before it notifies anybody. Status: IMPLEMENTED_NOT_VERIFIED.
