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

## Access changes on the audit trail (pinned by `AccessChangesAreOnTheTrailTest`)

Every change of who may do what writes a row in the workspace's own `audit_logs`: actor (`user_id`), target (`auditable`), and `changes.before` / `changes.after`. Found missing and fixed at source: `before` on `user.role_changed` (role and custom role), `access.role_updated`, `access.rules_changed`, `access.role_deleted`, `api_key.rotated/revoked`, every report-link state change (`revoked`, `paused`, `archived`, `regenerated`) and `sales_team.updated` (members before and after, so a person leaving a team is visible); `after` on role, key, person, link and team creation; `user.deleted` now says what the person held. No plain API key, password, link token or password hash appears in any row. The screen (`GET /audit`) is read by admin and manager only, and each workspace sees only its own rows. Not covered here: the platform owner's per-person module change (`PlatformAuditLog`, see `PersonModuleAccessAuditTest`).
## Isolation of routes that need query options (`QueryOptionsIsolationTest`)

`CompanyIsolationMatrixTest` reads the route table, so every new route with an id is walked with Company B's ids the day it exists. It calls a parameter-less route bare, though, and a route that needs options answers 422 to a bare call and shows nothing. `QueryOptionsIsolationTest` asks for the numbers: `ad-kpis` at campaign, ad set and ad level with a platform and with B's ids; `analytics/breakdown` for every dimension, every cross with `status`, every filter carrying B's ids (project, campaign, ad, campaign ref, ad ref count nothing) and each cell's own list link; `dashboard/journey` for 1 to 365 days and a negative one; the form journey and answers. Two workspaces, six roles. Result on develop: no leak; A's own numbers come back, so an empty answer is not the reason.

Routes and options in open pull requests that need a case after they merge (not stacked here; the route walk covers their ids automatically, the options below need an explicit case):

| PR | Route or option | Case to add |
|---|---|---|
| #1121 | `analytics/breakdown` rep action dimension | add the key to the dimension loop; assert counts and each cell list hold only A |
| #1077, #1060 | journey `arrived`, `reached`, `waiting` open their lists, with the window | follow each step's list link with B's ids |
| #1116, #1064 | ad leads and qualified lists at campaign, ad set and ad level; entry-level lists | open the link with B's campaign, ad set, ad ids |
| #1087, #1050 | link builder dimensions and small groups | a link made from A cannot name B's project or partner |
| #1086 | structured form answers (question, form, version) | answers of B's form uuid through A |
| #1066 | `GET /qualification/rules` (read-only for reps) | all roles, nothing of B, external roles refused |
| #1108 | `POST /leads/{uuid}/template-reply` | B's lead uuid is 404 for A; the draft holds nothing of B |
| #1083 | `GET /imports/{uuid}/history/reconcile` | B's import uuid is 404 for A |
| #1068 | `POST /report-schedules/{uuid}/approve` | B's schedule uuid is 404 for A; approval is by the right role only |
| #1051 | `GET /ad-hierarchy/path` | B's branch ids give nothing |
| #1041 | `GET /tracking/links/{uuid}/macros` | B's link uuid is 404 |
| #1039 | `GET /leads/{uuid}/sales` | B's lead uuid is 404 |
| #1114 | public report links | covered by `PublicReportLinkHardeningTest` in the same PR |
