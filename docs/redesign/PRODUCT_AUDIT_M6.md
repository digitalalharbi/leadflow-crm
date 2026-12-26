# Product audit M6 — Omnichannel (read from the code, 26 Dec 2026)

Status words: REAL = UI to server to data, tested; PARTIAL; MISSING. Nothing here is LIVE_VERIFIED; no real customer workspace was touched.

| Requirement | State | Evidence | Next / dependency |
|---|---|---|---|
| Unified inbox | REAL | `InboxController` counts/tally/selection; `/inbox` tabs; chips equal the list they open | M1 compact kit (#729/#750/#751) |
| Conversation tied to the right customer | REAL for WhatsApp (phone normalised, same key as duplicates, `InboundWhatsappProcessor`); email by reply token or `In-Reply-To`/`References` ids inside the tenant (`EmailInboundController::original`, #719) | tests in `EmailRepliesComeBackTest` | email reply by sender address is refused on purpose (no guessing) |
| Assign conversations to the team | REAL | `NeedsAssignmentBoard`, bulk endpoint, `inbox-who-unassigned` | none |
| Follow up the unanswered | REAL | SLA chips late/soon (`wasLate`/`wasSoon`), `inbox-sla` state | tune with M3 rules |
| Response speed and quality | PARTIAL | `ContactMetrics` is the source; email reply now stamps `first_response_at` and `first_contact_at` (`InboundEmailRecorder`, #717) | quality score beyond speed is MISSING |
| Templates and ready replies | REAL | `TemplateLibrary`, WhatsApp templates with provider approval state, per-project template | WhatsApp tab compacted in #751 |
| Send/receive/delivery/failure log with reason | REAL | `EmailLog` (SmartTable), delivery board, `FailureReasons` slices on the centre | WhatsApp delivery truth waits on a connected provider |
| Approvals for sensitive actions | REAL | `ApprovalsBoard` + `decideHistory`; automation `held()`; AI sends wait for a person | none |
| Reliable inbound reply handling | PARTIAL, owner setting needed | see below | owner |
| Stop actions on a disconnected channel | REAL (done with M3) | `ActionExecutor::held()` -> `Recovery::channelNotConnected()`; `AutomationUnconnectedChannelTest` | none |
| No duplicate or unintended sends | REAL for inbound WhatsApp (unique index on `provider_message_id`, no SELECT-then-insert) and WhatsApp send (idempotency key before dispatch, one try, `TransmitWhatsappMessage`); email send keeps `provider_message_id` and recovers stalled `sending` rows | existing tests; 10-minute sweep | an end-to-end double-send test for email is MISSING |

## Why replies show "0 replied" (what the code proves)

`SendEmailMessage` sets `Reply-To` to `reply+<token>@EMAIL_INBOUND_DOMAIN` only when `services.email_inbound.domain` is set; otherwise it falls back to the integration's from address or `leadflow_mail.reply_to` (the platform's `info@` mailbox). The inbound webhook (`EmailInboundController`) only receives mail that an inbound-parse provider (Postmark, SendGrid, Mailgun) routes to it. So with platform mail and no inbound domain, a customer's reply lands in a mailbox the product never reads, and no reply is recorded: "0 replied" is then a measurement gap, not proof nobody answered. A workspace with its own connected mailbox is read by `MailboxInbox` (matched by sender inside the tenant) and does not have this gap.

Owner setting, exactly: set `EMAIL_INBOUND_DOMAIN` and `EMAIL_INBOUND_SECRET` on the server, route that domain's mail to `/email/inbound` at an inbound-parse provider, and rotate `MAIL_PASSWORD` (platform mail still fails authentication). Not provable from here: whether those are set on production.

## Next, by value

1. Show on the inbox and reports when replies cannot be measured (no inbound domain and no connected mailbox) instead of "0" (absent is "—").
2. Email double-send end-to-end test.
3. Reply-quality measure beside speed, defined once in `ContactMetrics`.
