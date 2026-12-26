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
