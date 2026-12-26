# PRODUCT_AUDIT_M3 — integration truth, omnichannel, reliability (sections 5, 6, 11)

Read from the code of `origin/develop` at `175291df` on 26 December 2026. Nothing here was run against Nasl, Rawaq or a
real platform. Status words: VERIFIED (a named test proves it), IMPLEMENTED_NOT_VERIFIED, PARTIAL, MISSING.

Question asked of every row: is it real from screen to server, or only drawn; is its number defined, with a period and a source,
and does it open its list; what happens when the channel under it is down.

## What is real already (do not rebuild)

| Area | Where | Real? | Evidence |
|---|---|---|---|
| Connection status per channel, one vocabulary (connected, failing, reconnect, expiring, backing off, paused, waiting for the owner) | `ConnectionTruth`, `IntegrationHub` | Real, server side, per workspace | `IntegrationHubTest` |
| "Ever worked" is evidence, not credentials | `IntegrationHealthReport` (lead seen, receipt seen, mail opened) | Real | `IntegrationHubTest` |
| Pull failures, backoff, safe retry through the existing paths | `Integration::isBackingOff`, `IntegrationHub::retry`, `PullFailure` | Real | `IntegrationHubTest` |
| Forged or unsigned webhooks counted, never trusted | `RejectedDeliveries`, `webhook_logs` | Real | existing webhook tests |
| Failed jobs per workspace, retry | `Queues/QueueBoard`, `QueueRetry`, `TenantTaggedFailedJobs` | Real | existing tests |
| Outcome feedback to ad platforms (OUTCOME_FEEDBACK) | `Domain/Conversions`: `OutcomeGate` (consent, identifier, capability, approval, credentials, event mapping), six exporters, `SendConversionExport` (4 tries, backoff 60/300/1800 s), unique `(tenant, lead, platform, event)` | Real and safe; OFF by default; every held outcome carries a reason code | conversion tests |
| Delivery failure classification and alert once per cause per day | `FailureReasons`, `DeliveryWatch` | Real | existing tests |
| Send rules before pressing send | `SendPreflight` | Real | existing tests |
| Duplicate sends | `idempotency_key` on `lead_messages`, unique outcome per lead, `claimed_at` | Real | existing tests |

## Gaps found, with priority

| # | Gap | Kind | Priority | Done here |
|---|---|---|---|---|
| 1 | A channel read "connected" from saved credentials, so a mail login the server refuses 800 times (the production state of platform mail) still showed healthy | Cosmetic status | P0 | Yes: `ChannelHealth` |
| 2 | Automation checked only "WhatsApp is not connected" (credentials); an email step ran and queued retries against a refused login. A WhatsApp number whose token was revoked after connecting kept receiving queued steps | Missing | P0 | Yes |
| 3 | A message campaign ran against a refused mail login: every lead was written and then failed, which also burns the audience of a one-time campaign | Missing | P0 | Yes: held, with reason, resumes by itself |
| 4 | The board said failing but not why or who fixes it, and not what is stopped because of it | Partial | P0 | Yes: `send_down` on the card and in the channel drawer |
| 5 | Lead pull and webhooks: failure queue and retry exist; a per-provider "last real success" is shown (`last_event_at`) but no definition or period printed with it | Partial | P1 | Yes: `sync` on the card = last read that counted (`SyncHealthBoard`), reason, whose move, rows waiting; a read that is late turns a "connected" card to failing |
| 6 | Outcome feedback has no screen-level proof yet that a platform accepted a real event: needs the owner's platform credentials and `OUTCOME_FEEDBACK_<PLATFORM>` switched on | BLOCKED_EXTERNAL | P1 | No (nothing to invent) |
| 7 | Inbound replies: matched by phone and by `ref`; no "unanswered conversation" age measure on the integrations side | Partial (section 6; age of an unanswered conversation stays with M6: `ContactMetrics`, SLA chips, #774) | P1 | Only the integration half: the email card says when a reply cannot come back at all (`receive`) |
| 8 | Probe policy: after the wait, one attempt goes as a probe; a burst of queued steps at that instant all pass until the first failure lands | Known limit of the fix | P2 | Yes: after the wait exactly one step takes a probe token (`ChannelHealth::stops`), the rest keep waiting until it lands |
| 9 | CampaignsHub: spend and platform metrics are entered by hand (`campaign_spend`) or synced by Mohtam's own ad adapters; no link to CampaignsHub | Decision needed | P2 | Recommendation only: `docs/redesign/M3_CAMPAIGNSHUB_INTEGRATION.md` |

## What the new reading means (definitions)

`ChannelHealth::read(channel)` for `whatsapp` and `email`, tenant scoped, from `lead_messages` outbound rows, sandbox providers
(`mock`, `log`) excluded:

- Source: the last 48 hours of outbound failures, classified by `FailureReasons`.
- `down`: at least 2 failures whose group is `mail_credentials` or `whatsapp_not_connected`, none of them older than the last
  successful send (status sent, delivered or read) or the last time the integration was saved.
- It heals by itself: one message that goes through, or saving the connection again, ends it. A customer's opt-out, one bad number
  or one unapproved template never makes a channel down.
- `blocking` (automation): down and the last failure under 30 minutes old. After that one attempt may go as a probe.
- Campaigns read `state` only, so a mass send is never a probe. A held campaign becomes `scheduled` for +30 minutes with
  `filters._held = {reason, actor, failures, since}`; the five-minute sweep brings it back, and the hold is cleared when it runs.

Where it shows: the channel card (`status: failing`, `send_down`), the channel drawer banner (reason, count, whose move, what is
stopped), the campaign row chip, and the automation step's own log line ("متوقف: ...").

## Tests

`backend/tests/Feature/ChannelTruthTest.php` (6): down only after two refusals; heals on a later success; sandbox sends never
count; one workspace's refusals never stop another's channel (the isolation test, named
`test_one_workspaces_refused_mail_never_stops_another_workspaces_channel`); automation skips with the reason and probes after the
wait; a campaign waits with the reason and goes out once the channel heals (the journey: refusals, held, heal, sent, hold cleared).
Frontend: `SendDownNotice.test.tsx` (2).

## Not done, and why

- No real send, no real platform call, nothing on Nasl or Rawaq.
- Gap 6 needs the owner's platform apps; gaps 5 and 7 are next in line.
- Production is not changed by this document; this is `IMPLEMENTED_NOT_VERIFIED` until a release is deployed and looked at.
