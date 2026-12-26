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

## Role by route table (generated by measuring, pinned by `SensitiveRoutesRoleMatrixTest`)

Settings, security, people, roles, API keys, exports, report links and the audit trail. A mark means the server lets the role in; a dash means it answers 403. Columns: admin, manager, sales, marketing, sales manager, project manager, finance, client viewer, broker viewer. Measured against real records of one workspace with a second workspace beside it; the test fails when any cell changes or a route appears or leaves these areas.

| Route | adm | mgr | sal | mkt | s.mgr | p.mgr | fin | cli | brk |
|---|---|---|---|---|---|---|---|---|---|
| `DELETE access/roles/{uuid}` | x | - | - | - | - | - | - | - | - |
| `DELETE api-keys/{uuid}` | x | - | - | - | - | - | - | - | - |
| `DELETE invitations/{uuid}` | x | - | - | - | - | - | - | - | - |
| `DELETE report-layouts/{uuid}` | x | x | - | x | - | - | - | - | - |
| `DELETE report-schedules/{uuid}` | x | x | - | x | - | - | - | - | - |
| `DELETE report-shares/{uuid}` | x | x | - | x | - | - | - | - | - |
| `DELETE settings/suppressions/{uuid}` | x | x | - | - | - | - | - | - | - |
| `DELETE users/{uuid}` | x | - | - | - | - | - | - | - | - |
| `GET access` | x | - | - | - | - | - | - | - | - |
| `GET access/users/{uuid}` | x | - | - | - | - | - | - | - | - |
| `GET api-keys` | x | - | - | x | - | - | - | - | - |
| `GET audit` | x | x | - | - | - | - | - | - | - |
| `GET automation/history/export` | x | x | x | - | - | - | - | - | - |
| `GET exports` | x | x | x | x | x | x | x | x | x |
| `GET invitations` | x | - | - | - | x | - | - | - | - |
| `GET leads/export` | x | x | - | x | x | - | - | - | - |
| `GET report-layouts` | x | x | - | x | - | - | - | - | - |
| `GET report-shares` | x | x | - | x | - | - | - | - | - |
| `GET report-shares/{uuid}/analytics` | x | x | - | x | - | - | - | - | - |
| `GET report-shares/{uuid}/export` | x | x | - | - | - | - | - | - | - |
| `GET report-shares/{uuid}/preview` | x | x | - | x | - | - | - | - | - |
| `GET report-shares/{uuid}/schedules` | x | x | - | x | - | - | - | - | - |
| `GET report-shares/{uuid}/whatsapp` | x | x | - | x | - | - | - | - | - |
| `GET reports/campaign-quality/export` | x | x | - | x | - | - | x | - | - |
| `GET reports/export` | x | x | - | x | - | - | x | - | - |
| `GET settings` | x | x | x | x | x | x | x | - | - |
| `GET settings/inbox-auto-replies` | x | x | x | x | x | x | x | - | - |
| `GET settings/qualification-rules` | x | x | x | x | x | x | x | - | - |
| `GET settings/self-approval` | x | x | x | x | x | x | x | - | - |
| `GET settings/suppressions` | x | x | - | - | x | - | - | - | - |
| `GET users` | x | x | - | - | x | - | - | - | - |
| `GET users/assignable` | x | x | x | x | x | x | x | x | x |
| `PATCH access/roles/{key}` | x | - | - | - | - | - | - | - | - |
| `PATCH api-keys/{uuid}` | x | - | - | - | - | - | - | - | - |
| `PATCH report-layouts/{uuid}` | x | x | - | x | - | - | - | - | - |
| `PATCH report-schedules/{uuid}` | x | x | - | x | - | - | - | - | - |
| `PATCH report-shares/{uuid}` | x | x | - | x | - | - | - | - | - |
| `PATCH settings` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/branding` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/custom-fields/{uuid}` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/inbox-auto-replies` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/lost-reasons/{uuid}` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/qualification-rules` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/security` | x | - | - | - | - | - | - | - | - |
| `PATCH settings/self-approval` | x | - | - | - | - | - | - | - | - |
| `PATCH users/{uuid}` | x | - | - | - | - | - | - | - | - |
| `POST access/roles` | x | - | - | - | - | - | - | - | - |
| `POST api-keys` | x | - | - | - | - | - | - | - | - |
| `POST api-keys/{uuid}/rotate` | x | - | - | - | - | - | - | - | - |
| `POST exports` | x | x | x | x | x | x | x | x | x |
| `POST exports/{uuid}/link` | x | x | x | x | x | x | x | x | x |
| `POST invitations` | x | - | - | - | - | - | - | - | - |
| `POST invitations/{uuid}/resend` | x | - | - | - | - | - | - | - | - |
| `POST report-layouts` | x | x | - | x | - | - | - | - | - |
| `POST report-layouts/{uuid}/duplicate` | x | x | - | - | - | - | - | - | - |
| `POST report-shares` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/draft` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/archive` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/duplicate` | x | x | - | - | - | - | - | - | - |
| `POST report-shares/{uuid}/email` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/pause` | x | x | - | - | - | - | - | - | - |
| `POST report-shares/{uuid}/regenerate` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/resume` | x | x | - | - | - | - | - | - | - |
| `POST report-shares/{uuid}/revoke` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/schedules` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/snapshot` | x | x | - | x | - | - | - | - | - |
| `POST report-shares/{uuid}/whatsapp` | x | x | - | x | - | - | - | - | - |
| `POST settings/custom-fields` | x | - | - | - | - | - | - | - | - |
| `POST settings/lost-reasons` | x | - | - | - | - | - | - | - | - |
| `POST settings/qualification-rules/run` | x | - | - | - | - | - | - | - | - |
| `POST settings/suppressions` | x | x | - | - | - | - | - | - | - |
| `POST users` | x | - | - | - | - | - | - | - | - |
| `POST users/{uuid}/password-link` | x | - | - | - | - | - | - | - | - |
| `PUT access/rules` | x | - | - | - | - | - | - | - | - |

Read from it:
- Everything that writes settings, security, users, invitations, roles, API keys, custom fields, lost reasons and qualification rules is admin only.
- Exports of leads reach admin, manager, marketing and sales manager; report exports reach admin, manager, marketing and finance. Client and broker viewers reach no export except their own file list (`exports`), which each person sees only for their own files.
- The audit trail (`GET /audit`) is admin and manager; a matrix role needs the audit right and must not be limited to projects (`AuditLogsRoleMatrixTest`).
- Marketing can list API keys (prefix, scopes, last use; never a secret) because its matrix holds `integrations.view`; it cannot create, change, rotate or delete one.
- `report-schedules` PATCH/DELETE and report-link writes reach marketing as the report-link right says; sales reaches none of the report-link routes.
