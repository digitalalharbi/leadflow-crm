# Execution log — directive of 11 December 2026

Short, mechanical, updated as work lands. After a context break, resume from here, not from a re-read of the
repository. Git outranks this file. States: NOT_STARTED · IN_PROGRESS · IMPLEMENTED · TESTED · MERGED · DEPLOYED ·
LIVE_VERIFIED · BLOCKED_EXTERNAL. Nothing here is DEPLOYED or LIVE_VERIFIED without evidence in `PROJECT_STATE.md`.

## Pull requests

| PR | What | State |
|---|---|---|
| #304 | `PlatformSettings::apply()` fix for 3 failing backend tests | MERGED |
| #305 | `DateRangeBar` and Reports | MERGED |
| #306 | `restore-check.sh` fix, `DateRangeBar` on Reports and Home, execution policy, this log | MERGED |
| #307 | Pull back-off (5 min doubling to 6 h, reset on success; additive migration), date presets in the lead filters, two e2e fixes | MERGED |
| #308 | Test connection per source (reads only) | MERGED |
| #309 | Dead letter: pulled rows that cannot be ingested are kept (id and reason only), `GET /integrations/{uuid}/failures` | MERGED |
| #311 | Failed-rows list in the sync result dialog | MERGED |

## Requirements

What exists was read in the code on 2026-12-11, not assumed. Domains already present are extended, not rebuilt.

| Area | State | Evidence / next |
|---|---|---|
| Restore check (`RESTORE_CHECK=FAIL`) | IMPLEMENTED | Bounded wait on `127.0.0.1` with a real query. Needs one server run to read `RESTORE_CHECK=PASS` |
| SMTP authentication | BLOCKED_EXTERNAL | Needs `MAIL_PASSWORD` rotated by the owner; then read `email_auth_failure` in the next deploy log |
| Settings centre (console controls the system) | MERGED | #302; follow-up fix #304 |
| Unified date filter | IN_PROGRESS | Reports, Home (#306) and Leads (#307) done. Remaining: Campaigns, Automation, Calls. Default «هذا الشهر» changes e2e specs; separate step |
| Integration hub, health, evidence-based state | IMPLEMENTED (pre-existing) | `IntegrationHealthReport`, `IntegrationState`, `/integrations/health`, per-provider sync. Done: back-off (#307), test connection (#308), dead letter and its list (#309, #311). Remaining: provider-specific checks beyond the generic probe |
| OAuth | Meta, Google: IMPLEMENTED (pre-existing). TikTok, Snapchat, LinkedIn: BLOCKED_EXTERNAL | They use a pasted token today. A flow needs a developer app registered per platform (client id, secret, redirect URI) entered in the settings centre; writing it without one would mean guessing endpoints and scopes that cannot be tested |
| Automation engine and library | IMPLEMENTED (pre-existing) | `Domain/Automation` (engine, guardrails, journeys, pack). Library breadth and rule-builder UX not yet reviewed |
| AI agents | IMPLEMENTED (pre-existing) | `Domain/Agents` (orchestrator, leads, sales, reports, follow-up, campaign, creative) |
| Conversion feedback to ad platforms | IMPLEMENTED (pre-existing) | `Domain/Conversions` (adapters, health, hashing). Live proof needs real credentials |
| Notifications and alerts | IMPLEMENTED (pre-existing) | `Domain/Notifications` |
| Real-time | IMPLEMENTED (pre-existing) | `LeadFeedUpdate`, `LeadOutcomeRecorded` events, `channels.php` |
| Platform admin operations (scheduler, queue, backups) | IMPLEMENTED (pre-existing) | Readiness centre reads heartbeats; not rebuilt |
| Omnichannel inbox, chat admin, MCP, CampaignsHub bridge | NOT_STARTED | Needs a design pass against what `Domain/Conversation` and `Domain/Agents` already do |
| HttpOnly cookie sessions | NOT_STARTED | `POST_LAUNCH_SECURITY.md`; own PR, own risk review |
| Release v0.9.17 | NOT_STARTED | Release PR `develop` → `main` after #304 and #306 merge; carries #298, #302, #305/#306 |

## Next safe actions

1. Merge #304 when E2E is green; merge `develop` into #306; merge #306 when green; close #305 as duplicate.
2. Per-provider integration monitoring: cursor, backoff, dead letter, test-connection (backend and UI, one PR).
3. DateRangeBar on the remaining list pages (one PR, with the e2e specs it touches).
