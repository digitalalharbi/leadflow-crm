# M2 governance read-through (26 Dec, no PHP available: read, not run)

Method: read the code on `develop`; nothing was executed on the server side (packagist refused, PHP 8.4 absent). Conclusions are what the code says, not what a test proved.

## Unscoped queries outside the platform console

`grep -n "withoutScope\|withoutGlobalScopes" app/Http/Controllers` outside `SuperAdmin`/`Platform`: 30 uses, each read.

| Where | Why it is unscoped | What stops a cross-workspace read |
|---|---|---|
| Signed export, signed file | A signed URL has no session | The row is looked up with the `tenant_id` the URL is signed for |
| Shared report, share preview | A public link has no session | Found by `token_hash`; the tenant is the link's own |
| Tracking redirect, beacon, tracker script, external form | Public click or script | Found by an unguessable token; tenant read from the link row |
| Email inbound, email tracking | A reply or open has no session | Found by a per-message token; lead and tenant read from the message row |
| Sheet ping | Google's script runner, no session | `uuid` plus a constant-time compare of `push_token`; same 404 for unknown and wrong |
| Meta deauthorisation | Meta calls with a Meta user id | Acts per matching connection inside that connection's own tenant (`withTenant`) |
| WhatsApp number claim | Two workspaces must not claim one number | Read-only existence check |

No gap found by reading. These paths are covered by existing tests where they exist (`SharedReportDownloadTest`, `LiveReportShareTest`, `WebhookReadinessTest`, `WhatsappSecurityTest`, `SecurityRound3Test`); I did not re-run them.

## What a person with PHP should still do

1. Run `RoutePermissionCoverageTest` and `roleSweep` on a clean `vendor` (the SPA side passed: 97 tests).
2. Confirm every `withoutScope` row above has a two-workspace test; add one where the table has none (candidates: the Meta deauthorisation and the sheet ping).
3. A non-destructive migration, if one is needed, goes in its own PR with a restore test.

## Not examined

Session lifetime and revocation beyond what `SECURITY.md` lists; app-key naming and rotation screens (names only, never values); the audit trail's retention. None was changed.

## Open owner decision: what a sales rep may read in Settings (no behaviour changed)

`config/permissions.php` gives the sales role `settings.view`, so a rep today can read five Settings screens' data: `GET /settings`, `/settings/inbox-auto-replies`, `/settings/self-approval`, `/settings/qualification-rules` and `/readiness/email-dns`. They cannot change any of them (proved by `RoleAreaSweepTest`, #959, which asks every settings write route as a rep).

The question for the owner: should a rep see the qualification rules (how a score is made) and the auto-reply and self-approval settings, or only the managers? Reading them lets a rep understand why a lead scored as it did; hiding them removes a view of how the workspace is run. Nothing was changed. If the owner chooses to hide them, the change is to take `settings.view` from the sales role for those routes (or give them their own area) and update `RoleAreaSweepTest` and `src/test/roleSweep.test.tsx` in the same PR.

### What each role gets from the five Settings reads (measured, 26 Dec, no behaviour changed)

Each role asked `GET` on the five routes, in one workspace, on `develop`. 200 = answered, 403 = refused.

| Role | `/settings` | `/settings/inbox-auto-replies` | `/settings/self-approval` | `/settings/qualification-rules` | `/readiness/email-dns` |
| --- | --- | --- | --- | --- | --- |
| admin | 200 | 200 | 200 | 200 | 200 |
| manager | 200 | 200 | 200 | 200 | 200 |
| sales | 200 | 200 | 200 | 200 | 200 |
| marketing_manager | 200 | 200 | 200 | 200 | 200 |
| sales_manager | 200 | 200 | 200 | 200 | 200 |
| project_manager | 200 | 200 | 200 | 200 | 200 |
| finance | 200 | 200 | 200 | 200 | 200 |
| client_viewer | 403 | 403 | 403 | 403 | 403 |
| broker_viewer | 403 | 403 | 403 | 403 | 403 |

Reading it: every internal role reads all five, so the open question is wider than the sales rep: the answer to "should a rep see qualification rules" also decides it for finance, marketing and project roles. External windows (client, broker) see none. Writes on these routes are refused for a sales rep (`RoleAreaSweepTest`, #959). Custom roles built on `/access` follow their matrix (`CustomRoleSweepTest`, #962).

## Sessions, app keys and audit retention (read from code, 2026-12-26; not executed)

Sessions
- Token lifetime: `SANCTUM_EXPIRATION` defaults to 30 days; a sign-in without "remember me" gets 12 hours (`AuthController::login`). Expired tokens are pruned daily (`sanctum:prune-expired --hours=24` in `routes/console.php`).
- Ending sessions: a password change, an email change (all but the current one), deactivating or removing a person, and suspending a workspace delete their tokens. The person's device list (`AccountSecurityController`, tokens named `spa-%`) lists and ends sessions one by one or all others.
- Role or permission changes need no revocation: permissions are computed from the user on each request, so a demotion applies on the next call. Support (impersonation) sessions are separate tokens, ended from `ImpersonationController`.
- Gap found: none that needs a migration. Not checked by a test here: that a role downgrade takes effect on a token issued before it (the design implies it; worth one test in CI).

App keys (names only, `config/integrations.php`)
- Ad and mailbox apps: `META_APP_ID/SECRET/VERIFY_TOKEN`, `TIKTOK_APP_ID/SECRET`, `SNAPCHAT_CLIENT_ID/SECRET`, `LINKEDIN_CLIENT_ID/SECRET`, `X_CONSUMER_KEY/SECRET`, `GOOGLE_ADS_CLIENT_ID/SECRET/DEVELOPER_TOKEN`, `GOOGLE_SHEETS_CLIENT_ID/SECRET`, `MAILBOX_GOOGLE_*`, `MAILBOX_MICROSOFT_*`.
- Naming follows each provider's own words (`APP_ID`, `CLIENT_ID`, `CONSUMER_KEY`), which is consistent per provider and not worth renaming. Rotation: workspace API keys, webhook secrets, report links and sheet ping tokens each have their own rotate path; the platform app keys rotate only on the server's `.env.production` (owner).

Audit retention
- Nothing prunes `audit_logs`: rows are kept without limit. That is right for a trail, but the table grows with every action. Adding a retention window deletes records, so it is an owner decision, and an archive-then-prune job would need a migration (own PR, with a restore test). Not started.

## Hidden in the screen, refused by the server; AI agents (27 Dec)

- `HiddenSettingsRefusedByServerTest`: every parameterless route of the settings, report-sharing and export areas (more than 15 found by the test itself) is called by each specialised built-in role, and by three roles built in the matrix, with a second workspace present. Wherever the role's own table does not hold what the route asks, the answer is a refusal (never 2xx, never a server error). No gap found; the settings tabs the screen hides (`settings.edit`) are the same ones the server refuses.
- Found and fixed: the agents' briefings (`/agents/briefings/*`) returned a lead's number and e-mail to roles without the contact right (finance, marketing manager) when typed into the lead's name, because the free-text redaction covered lead screens but not agent paths. `agents/*` and `agent-reports` are now in `HideRestrictedFields::LEAD_PATHS`. `AgentBriefingContactsHiddenTest` fails without the change (checked) and also asserts another workspace's lead never shows.
- AI agents: an AI client (MCP key) acts as its person and only through that person's rights (`AnAiClientActsAsItsPersonTest`, M9's file, not repeated here). The in-product agents screen is gated by the lead-export policy and `campaigns` area; the answer below is what each role sees, redacted now as above.
