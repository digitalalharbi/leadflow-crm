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

## Owner decision, applied 27 Dec: Settings by responsibility

The owner ruled that the Settings screens are not open to every internal role. Integrations, security, users, permissions and administration stay with the roles that are trusted with them; the sales rep reads only the qualification criteria their work needs and changes no general rule. Applied on the server (`RoutePermission`, `EnforcePermissions`, `config/permissions.php`) and in the front-end role table; `SettingsByResponsibilityTest` proves it on the real routes, and a second workspace shows that what one sets is not read by the other.

Measured on the real routes (200 = read, 403 = refused); the same table is asserted in the test.

| Role | `/settings` | `/settings/inbox-auto-replies` | `/settings/self-approval` | `/settings/qualification-rules` | `/readiness/email-dns` |
| --- | --- | --- | --- | --- | --- |
| admin | 200 | 200 | 200 | 200 | 200 |
| manager | 200 | 200 | 200 | 200 | 200 |
| sales_manager | 403 | 200 | 403 | 200 | 200 |
| marketing_manager | 403 | 200 | 403 | 403 | 200 |
| project_manager | 403 | 403 | 403 | 200 | 403 |
| finance | 403 | 403 | 403 | 403 | 403 |
| sales | 403 | 403 | 403 | 200 (read only) | 403 |
| client_viewer | 403 | 403 | 403 | 403 | 403 |
| broker_viewer | 403 | 403 | 403 | 403 | 403 |

How it works
- Qualification criteria are read by whoever works leads (`leads.execute`); the auto-replies and the mail DNS check by whoever runs messaging (`automation.view`). Both are read-only alternatives to `settings.view`, so a workspace-built role that holds `settings.view` still reads them. Every write stays with `settings`.
- The settings screen itself and self-approval need `settings.view`, which is now held by admin and manager only (the table no longer lists it for sales, marketing, sales manager, project manager and finance).
- The sales rep is decided by a long-standing policy rather than by the table, so `RoutePermission::closedToRep` closes everything under `settings/` and `readiness/` for them except reading the qualification criteria.
- Writes on all five are refused for every role below a manager (`SettingsByResponsibilityTest`).
- Exports and external report links do not read these settings; client and broker windows were already refused all five.

Before this change (measured the same way on `develop`): all seven internal roles answered 200 on all five routes.
