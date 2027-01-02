# Project state — مهتم (Leads CRM)

**What this file is.** The recovery checkpoint required by the owner's global operating policy: the
last verified commit, what is open, what verifies it, and the safe next action. Deliberately short
and mechanical, so a session resuming after context compaction knows exactly what it is resuming
from.

**What this file is not.** It is not the product narrative. [`README.md`](../README.md) describes
the product, [`docs/REQUIREMENTS_MATRIX.md`](REQUIREMENTS_MATRIX.md) carries requirement status,
and [`docs/GITHUB_FLOW.md`](GITHUB_FLOW.md) owns the branch and CI rules. Where this file and Git
disagree, **Git is right and this file is stale.**

Updated 2027-01-02.

## 2027-01-02 13:20 UTC — autopilot: PRODUCTION API DOWN (502); deploy of `a60e6bb6` failed twice; fix is #1174

Deploy run 53295373691, attempts 1 and 2: "The deployed release never became live … serving <none>", rolled back to
`c91d5764` both times, and the rollback did not recover. `/` is 200 (static shell); `/api/health` is 502 in every check
from 13:10 UTC; `/api/v1/public/plans` and `/api/v1/email-messages` were 502 too. No migration ran; no data was touched.

Cause, read from the log and config: `docker/nginx/api.conf` named the backend literally in `fastcgi_pass`, so nginx
resolves it once at start. Deploys recreate `backend` but leave `api` running. The backend's log shows it ready with no
request arriving. Not observed directly: the address change itself (no server access from the autopilot).

- **Owner, ends the outage now (on the VPS):** `docker restart leadflow-production-api-1`, then check `/api/health`.
- **Permanent fix:** #1174 resolves the name per request and makes the next deploy recreate `api`. Do not re-run
  53295373691 again without it or the restart: it failed the same way twice.
- **Release decision (owner or interactive session):** docs/GITHUB_FLOW.md holds release PRs until the last deploy reads
  `EVIDENCE: COMPLETE`, with no exception for a failed deploy, so the autopilot opens none. Either restart `api` and
  re-run the deploy, then release #1174 normally, or release #1174 directly as the repair.

## 2027-01-02 12:10 UTC — autopilot: release #1172 merged into `main` (`a60e6bb6`); deploy running, not verified

`develop` `8126685d` was green (CI run 53282903620), and so was #1172 on the same commit: Backend, Frontend and six
Playwright shards. It carries #1164, #1168, #1169, #1171; no migrations, no workflow or deploy changes. Deploy production
run 53295373691 and CI run 53295373740 started at 12:10 UTC. Until that deploy succeeds, `c91d5764` is the last version
verified live. Next: read run 53295373691 for the serving sha `a60e6bb6`, `FIRST_CLIENT_SMOKE` and `RESTORE CHECK`, and
check `/`; merge nothing into `main` while it runs. No version tag: releases since v0.9.28 are named by date.

## 2027-01-02 09:15 UTC — autopilot: `develop` `5a80d6c7` is red on two stale assertions; fix on `fix/roles-spec-my-day`

CI runs 53270726457 and 53273457483: Backend, Frontend and five Playwright shards passed; shard 3/6 failed
`roles.spec.ts:166` and `:184` in both. Not a flake: #1169 took `/work` out of the menu on purpose (it opens from
«يومي») and the spec still expected it there; #1169's own PR did not run the full suite. The spec now expects `/my-day`.
Nothing released; `main` = `c91d5764`. At 09:10 UTC `/`, `/api/health`, `/api/v1/public/plans` 200,
`/api/v1/email-messages` 401. Next: merge the fix when green, wait for a green `develop`, then release #1164, #1168, #1169.

## 2027-01-02 08:13 UTC — autopilot: #1169 merged into `develop` (`976518d5`); not released

#1169's own CI run 53268298689 passed (Backend, Frontend, affected browser specs; the full Playwright suite is skipped on
that PR). `main` = `c91d5764`, live. Waiting in `develop` for a release, with no migrations: #1164, #1168, #1169. Next:
when the `develop` CI run on `976518d5` or later is green, open a release PR to `main`, merge it when green, verify the
deploy. Open PRs #881, #893, #1157 conflict. At 08:09 UTC `/`, `/api/health`, `/api/v1/public/plans` 200 and
`/api/v1/email-messages` 401.

## 2026-12-29 — autopilot: release #1165 is LIVE_VERIFIED (`c91d5764`)

#1165 was merged by the owner account at 06:48 UTC. Deploy production run 52467425693 succeeded: `SMOKE: PASS` 9/0
(serving `c91d5764`), `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`. From this Mac: `/`, `/api/health` (healthy),
`/api/v1/public/plans` 200, `/api/v1/email-messages` 401. Mail still fails: `email_auth_failure count=457
last=2026-12-29 06:01 sent_after=0` (owner only: `MAIL_PASSWORD`). #1164 is in `develop`, not released. Open PRs #881,
#893, #1157 conflict; none is green. The autopilot queue is empty; the interactive session disables `mohtam-autopilot`.

## 2026-12-28 16:15 UTC — autopilot: #1164 merged into `develop` (`1c169892`); release #1165 is green and left unmerged

#1165 (`release/2026-12-28`, develop `f1426093` to `main`, opened 14:04 UTC by another session) is mergeable and its
Backend, Frontend and six Playwright shards passed. The autopilot did not merge it: it is not in its queue and merging
deploys to production. Owner or interactive session: merge #1165, then verify the deploy. #1164 is not part of it.
`main` = `90e698b3`, still not deployed. `/` and `/api/v1/public/plans` 200, `/api/v1/email-messages` 401.

## 2026-12-28 09:10 UTC — autopilot: `develop` `948d1afd` is fully green; queue empty, nothing released

CI run 52253976281 (started 08:09 UTC, 11:09 Riyadh): Backend, Frontend and all six Playwright shards passed. The code
is `2697b1f8`'s (only this file differs), so the earlier failures depend on when the suite runs; the date-dependent tests
are still unfixed. `main` = `90e698b3`, still not deployed (run 52012977348 failed). Open PRs #881, #893, #1157 conflict.
`/api/health` healthy, `/api/v1/public/plans` 200, `/api/v1/email-messages` 401. Releasing `develop` to `main` is not in
the autopilot queue: it waits for the interactive session. The interactive session disables `mohtam-autopilot`. A later
run that finds nothing new should write nothing.

## 2026-12-28 — autopilot: on `develop` `2697b1f8` only one PHPUnit test fails after a daytime rerun

CI run 52179408791, rerun jobs from 04:10 UTC (07:10 Riyadh): Playwright shard 4/6 passed, so all six shards are green;
Backend 1 failed, 5011 passed, 1 skipped (was 32 failed on the same commit at 22:12 UTC). The other failures therefore
depend on the time of day. Left: `DigestLinksAndPrivacyTest`, "every linked figure equals its list for each reader…",
`Failed asserting that 0 is identical to 2`; cause not diagnosed. Nothing was merged or released. `/api/health` 200.
Next (interactive session): fix that test or the code behind it, make the date-dependent tests hold across Riyadh
midnight, then release `develop` to `main` (`90e698b3` is still not deployed). The autopilot queue is empty.

## 2026-12-27 23:15 UTC — autopilot: nothing merged; `develop` (`2697b1f8`, after #1160) still red

CI run 52179408791: Backend 32 failed, 4980 passed, 1 skipped (was 47 on `12ca5fe9`); Playwright shard 4/6 failed (spec
not identified from the log). Most failing files are anomalies and insights (`AnomalySettingsTest`,
`InsightsAndAnomaliesTest`, `AutomationInsightsTest`, `AdOutcomesTest`). The run started 22:12 UTC, after midnight in
Riyadh, so a date dependence is still possible and unproven. No open `develop` PR is green. `/`, `/api/health`,
`/api/v1/public/plans` 200 and `/api/v1/email-messages` 401 at 23:13 UTC.

## 2026-12-27 22:15 UTC — autopilot: queue empty; `develop` (`12ca5fe9`) is still not releasable

v0.9.28 is tagged (`33f7f4d6`), so queue item 4 is done. `main` = `90e698b3`, still not deployed (run 52012977348 stopped
at the CI gate: `safari.spec.ts:80`, fixed by #1137 on `develop` only). On `develop` `12ca5fe9`, CI run 52175001410:
Backend 47 failed, 4965 passed; Playwright shard 3/6 failed `reports-tabs.spec.ts:65` (both attempts). Unproven guess:
the job ran at 21:51 UTC, already the next day in Riyadh, and `8a1c6621` had only 2 failures earlier that day, so many
of the 47 may depend on the date; rerun in daytime before reading them as regressions. Open PRs #881, #893, #1157
conflict; nothing was merged or released. By curl at 22:11 UTC `/` and `/api/v1/public/plans` 200,
`/api/v1/email-messages` 401. Owner only, unchanged: `MAIL_PASSWORD`, `mohtam:demo-access`, plan prices, the Google
sign-in invitation, the old demo workspace decision, the off-server backup destination. The interactive session disables
`mohtam-autopilot`.

## 2026-12-27 (next autopilot run) — why `develop` `8a1c6621` is red: two PHPUnit failures

The #1156 run (docs only, so the code is `develop`'s) finished the Backend job in about 22 minutes with 5010 passed,
2 failed, 1 skipped (job 161238798153). Not a flake by reading: both are tables that were not updated for new work.
- `KpiRegistryTest`: the `ad_contacted` figure has no entry in `KpiRegistry::EXTERNAL_SAFE`.
- `SensitiveRoutesRoleMatrixTest`: `POST report-schedules/{uuid}/approve` is not written into the role matrix.
Both are external-sharing / authorisation decisions, so the autopilot changed no code. Next (interactive session):
decide the two entries, merge into `develop`, then release.

## 2026-12-27 17:15 UTC — autopilot: queue empty; `develop` (`8a1c6621`) is not releasable yet

`main` is still `90e698b3`, not deployed (Deploy production run 52012977348 failed). #1137 merged into `develop`
(12:42 UTC). On `develop` `8a1c6621` (#1155), CI run 52123093521: Frontend and all six Playwright shards passed; the
Backend job was cancelled at its 30-minute limit (it took 16 minutes on `main` `90e698b3`), so a hang or a slowdown in
the PHPUnit suite is possible and not yet diagnosed. No PR is open into `develop` or `main`. `/` and `/api/health` 200
at 17:00 UTC. Next (interactive session): rerun or diagnose the Backend job, then release `develop`; the autopilot
queue does not include that release. Owner only, unchanged: `MAIL_PASSWORD`, `mohtam:demo-access` on the VPS, plan
prices, the Google sign-in invitation, the old demo workspace decision, the off-server backup destination.
The owner's interactive session disables `mohtam-autopilot`.

## 2026-12-27 — `main` = `90e698b3` (#1003) is NOT deployed: End-to-end failed

CI run 52012977344: Backend, Frontend and shards 1-4, 6 passed; shard 5/6 failed on `safari.spec.ts:80` on both mobile
projects, both attempts (`isVisible()` on the phone filters toggle does not wait, so the click was skipped). Deploy
production run 52012977348 is queued behind that gate. By curl at 01:09 UTC `/`, `/api/health`, `/api/v1/public/plans`
200 and `/api/v1/email-messages` 401, served by the previous release. Fix: PR #1137 into `develop` (test only). Next:
merge it when Backend, Frontend and every shard are green, then release `develop`.

## 2026-12-26 — release-b (#847) deployed to production, `DEPLOYED_SMOKE_PASS`; not seen by eye

`main` = `7768ae44` (#847). CI run 51972737506 passed; Deploy production run 51972737637 succeeded: `serving 7768ae44`,
`Nothing to migrate` at the deploy step, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS 9 passed,
0 failed`. By curl at 17:13 UTC: `/` and `/api/health` 200, `/api/v1/email-messages` 401; `/api/v1/public/plans` timed
out once from this Mac and answered 200 twice on retry. No signed-in look, so not `LIVE_VERIFIED`.

The autopilot queue is empty; the open `develop` PRs belong to the interactive session and the autopilot merged none.
Platform mail still fails authentication (`email_auth_failure count=627 last=2026-12-26 06:01 sent_after=0`). Owner
only: `MAIL_PASSWORD`, `mohtam:demo-access` on the VPS, plan prices, the Google sign-in invitation, the old demo
workspace decision, the off-server backup destination. The owner's interactive session disables `mohtam-autopilot`.

## 2026-12-26 — release-e (#754) deployed to production, `DEPLOYED_SMOKE_PASS`; not seen by eye

`main` = `2ef548d4` (#754). CI run 51840651219 passed; Deploy production run 51840651288 succeeded: `serving 2ef548d4`,
`FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS 9 passed, 0 failed`. By curl at 22:09 UTC (12-25):
`/`, `/api/v1/public/plans`, `/api/health` 200; `/api/v1/email-messages` 401. No signed-in look, so not `LIVE_VERIFIED`.

`develop` (`1f1222a5`) is ahead of `main`; its open radical2 PRs and next release belong to the interactive session.
The autopilot queue is empty. Platform mail still fails authentication (`email_auth_failure last=2026-12-25 08:13
sent_after=0`, count masked in the log). Owner only: `MAIL_PASSWORD`, `mohtam:demo-access` on the VPS, plan prices,
the Google sign-in invitation, the old demo workspace decision, the off-server backup destination.

## 2026-12-25 — release-e (#713) deployed to production, `DEPLOYED_SMOKE_PASS`; not seen by eye

`main` = `ac0e12b6` (#713, `release/2026-12-25-e`). Deploy production run 51821323330 succeeded: `serving ac0e12b6`,
`Nothing to migrate`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS` (191 = 191), `SMOKE: PASS 9 passed, 0 failed`.
By curl at 18:10 UTC: `/`, `/api/v1/public/plans`, `/api/health` 200; `/api/v1/email-messages` 401. No signed-in look,
so not `LIVE_VERIFIED`. This supersedes the "`baee94b9` is NOT deployed" entry below.

The autopilot queue is empty. The open radical2 / compact-design PRs into `develop` belong to the interactive session;
the autopilot merged none. Platform mail still fails authentication (`email_auth_failure count=729 last=2026-12-25 08:13
sent_after=0`). Owner only: `MAIL_PASSWORD`, `mohtam:demo-access` on the VPS, plan prices, the Google sign-in invitation,
the old demo workspace decision, the off-server backup destination. The owner's interactive session disables `mohtam-autopilot`.

## 2026-12-25 — radical2 compact workspace (M1), `IMPLEMENTED_NOT_VERIFIED`

Stacked frontend-only PRs, none merged: #723 (compact components, density), #748 (unified header, home metric strip,
compact pipeline), then `feat/radical2-compact-home` (home insights and recommendations as one tabbed panel, the expanded
side menu no longer scrolls inside the page). `frontend/scripts/layout-guard.mjs` runs by hand against a dev server
(`node scripts/layout-guard.mjs <url> [outDir] [ar|en] [light|dark] [widths]`) and exits 1 on page-level horizontal scroll,
elements past the viewport edge, or a scroll area not marked `data-scroll-area`. Not in CI; fixture data only; nothing seen on production.

## 2026-12-25 — `main` = `baee94b9` (#589) is NOT deployed: End-to-end failed

CI run 51672814865: Backend and Frontend passed, End-to-end failed (`campaigns.spec.ts:48`, `connect-sources.spec.ts:34/41`,
`cross/critical.spec.ts:84` among them; #622 counts 24 failures), so Deploy production run 51672814840 refused.
The last run that deployed is 51554351831 (`fba3571d`); run 51661749574 (`ca047006`) skipped the VPS step.
By curl at 01:15 UTC: `/` and `/api/v1/public/plans` 200, `/api/v1/email-messages` 401, `/api/health` healthy.

Fix in progress in another session: #622 (conflicting with `develop` at the time of this check; some specs already
fixed on `develop` by #603). The radical2 PRs are that session's work; the autopilot merged none of them.

## 2026-12-24 — release #519 deployed to production, `DEPLOYED_SMOKE_PASS`; not seen by eye

`main` = `fba3571d` (#519, `release/2026-12-24-b`). CI run 51554351790 passed; Deploy production run 51554351831
succeeded: `serving fba3571d`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS 9 passed, 0 failed`.
By curl at 13:09 UTC: `/`, `/api/v1/public/plans`, `/api/health` 200; `/api/v1/email-messages` 401. No signed-in
look on production, so not `LIVE_VERIFIED`. No tag since `v0.9.28`; no open PR at the time of this check.

Platform mail still fails authentication (`email_auth_failure count=789 last=2026-12-24 10:35 sent_after=0`).
Owner only: `MAIL_PASSWORD`. The autopilot queue stays empty; the owner's interactive session disables `mohtam-autopilot`.

## 2026-12-24 — release #509 deployed to production, `DEPLOYED_SMOKE_PASS`; not seen by eye

`main` = `5fe04aea` (#509, `release/2026-12-24-a`). CI run 51495706794 passed; Deploy production run 51495706791
succeeded: `serving 5fe04aea`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS 9 passed, 0 failed`.
By curl at 04:09 UTC: `/`, `/api/v1/public/plans`, `/api/health` 200; `/api/v1/email-messages` 401. No signed-in
look on production. This supersedes the "v0.9.29 NOT deployed" entry below. No tag since `v0.9.28`.

The autopilot queue is empty; the owner's interactive session disables the `mohtam-autopilot` task.

Platform mail still fails authentication (`email_auth_failure count=813 last=2026-12-23 23:15 sent_after=0`).
Owner only: `MAIL_PASSWORD`, `mohtam:demo-access` on the VPS, plan prices, the Google sign-in invitation, the old
demo workspace decision, the off-server backup destination.

## 2026-12-24 — v0.9.29 is on production: `DEPLOYED_SMOKE_PASS`, partly seen by eye

`main` = `5fe04aea` (#509, release of #414 and everything after it). CI 51495706794 passed Backend, Frontend and End-to-end;
Deploy production 51495706791: `serving 5fe04aea`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS 9 passed, 0 failed`.
The E2E specs that blocked the earlier releases were fixed first (#507, #508, #510, #511); #512 fixed a clock-dependent agents test.

Seen in a signed-in browser at 08:36 Riyadh: the served bundle changed from `index-BBsYfzkl.js` to `index-Bn7FlSHV.js`
(Last-Modified 04:04 UTC); home with the first-contact board, reports with the data-quality tab, integrations with
connection truth, automation, agents and inbox open with no error and no sideways scroll at phone width. `/api/v1/integrations/sync-health`
answers 200 and `/api/v1/settings/qualification-rules` answers 403 to that account (its role has no settings access).

Not seen: the qualification-rules panel and settings groups (needs a settings-role session), desktop widths, the inbox
send-safety chips. Not `LIVE_VERIFIED`. Mail still fails authentication (owner: rotate `MAIL_PASSWORD`).

## 2026-12-23 — v0.9.29 is on `main` but NOT deployed: End-to-end failed

`main` = `7a71bb39` (#414, radical upgrade: integrations, home, reports, agents, notifications). CI run 51334650639:
Backend and Frontend passed, End-to-end 1102 passed / 3 failed, so the deploy (run 51334650697) refused. Not tagged.
The three specs still described the old layout; `fix/v0929-e2e` updates them (the two spec files pass locally, 29/29).
Next: merge that PR into `develop` when green, open `develop` -> `main`, merge when green, tag `v0.9.29` on the merge
commit, verify the deploy.

## 2026-12-20 — release #359: deployed to production, `DEPLOYED_SMOKE_PASS`; not seen by eye

`main` = `314f9d8d1e86693446e6a4f37ea7d757efadcc99` (#359, develop `53e7da6` to main). It holds #349–#356, #358 and the
LeadCounters unification (one rule for every lead number on the dashboard, pipeline, digests and reports' lead lists).

Evidence, Deploy production run 50607384438, attempt 2: attempt 1 failed at "Refuse a server whose working tree is not
clean" because `ssh` to the VPS timed out (a connection failure, not a dirty tree); one re-run passed. Log: `Healthy
after 1s, serving 314f9d8d`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS 9 passed, 0 failed`.

Not done: `mohtam.pro` is refused from the agent shell (proxy 403), so no curl and no browser pass on production was made
by the agent. Nothing here is `LIVE_VERIFIED`: the new counts, the digest links and the messaging screens were not looked at
on production. Platform mail still fails authentication (`email_auth_failure count=764 last=2026-12-20 11:05
sent_after=0`): owner only, rotate `MAIL_PASSWORD`.

Next: a signed-in look on production at the dashboard, pipeline stage numbers and a daily digest link; then continue the
upgrade program items in `docs/UPGRADE_PROGRAM.md`.

## 2026-12-13 — v0.9.23 is `LIVE_VERIFIED`; the autopilot queue is empty

`main` = `27846d1c8220d057bc22c62017b65d891b52a632` (#346, tag `v0.9.23`): named menu sections and everyday Saudi
wording (#345). Evidence, Deploy production run 49119670356: serving `27846d1c`, `FIRST_CLIENT_SMOKE=PASS`,
`RESTORE CHECK: PASS`, nothing to migrate. By curl at about 16:00 UTC: `/` and public plans 200, `/api/health`
healthy, `/api/v1/email-messages` 401. The new wording was not reviewed by eye on production.

### التقرير النهائي

- **المنجز:** صدرت الإصدارات من v0.9.18 إلى v0.9.23 وكلها على الإنتاج. آخرها أسماء أقسام القائمة والصياغة السعودية اليومية. قائمة المهام فرغت، ولا توجد طلبات دمج مفتوحة غير توثيق هذا التقرير.
- **العائق:** بريد المنصة ما زال يفشل في المصادقة (`email_auth_failure count=642 last=2026-12-13 08:03 sent_after=0`).
- **على المالك وحده:**
  1. تغيير `MAIL_PASSWORD` في Hostinger وفي `/opt/leadflow-crm/.env.production` (السطر 131).
  2. تشغيل `mohtam:demo-access` على الخادم.
  3. تحديد أسعار الباقات في لوحة المنصة.
  4. دعوة دخول Google لبريده.
  5. قرار تعليق مساحات العرض القديمة (تعليق لا حذف).
  6. تحديد وجهة النسخ الاحتياطي خارج الخادم.
  7. تسجيل تطبيقات منصات الإعلان وإدخال معرّفها وسرّها في اللوحة.
- **لم يُجرَّب مع منصة حقيقية:** ربط الحساب الإعلاني، وسحب العملاء من خلاله، واستيراد السجل، وربط المساعد.
- **المهمة المجدولة** `mohtam-autopilot` لا تعطّل نفسها؛ تعطّلها من جلسة المالك التفاعلية.

## 2026-12-13 — v0.9.22 is LIVE; releases since v0.9.18

| Release | `main` | Deploy evidence |
|---|---|---|
| v0.9.18 | `b2fc802` (#325) | verified live 2026-12-12 |
| v0.9.19 | `ac45002` (#328) | `LIVE_VERIFIED` 2026-12-12 16:34 UTC: serving `ac450023`, smoke and restore check PASS |
| v0.9.20 | `9d5ea0f` (#334) | `LIVE_VERIFIED` 2026-12-12 18:24 UTC: serving `9d5ea0f4`, smoke and restore check PASS, migrations `140000`/`150000` |
| v0.9.21 | `1f70f47` (#337) | run 49032739644: serving `1f70f478`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS` |
| v0.9.22 | `bc7b789` (#343) | run 49065325745: serving `bc7b789c`, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, migrations `160000`/`170000` DONE |

v0.9.22 holds #338–#342. By curl on 2026-12-13: `/` 200, `/api/health` healthy, `/api/v1/email-messages` 401, and
`/.well-known/oauth-authorization-server` answers JSON. Ad-account approval and assistant approval are deployed but not
tried with a real platform app or a real assistant.

**Platform mail still fails authentication** (`email_auth_failure count=683 last=2026-12-13 05:01 sent_after=0`, read
from the v0.9.22 deploy log). Owner only: rotate `MAIL_PASSWORD` at Hostinger and in the server's
`.env.production`. `RESTORE_CHECK=FAIL`, recorded below for v0.9.16, is closed. The autopilot queue is empty.

v0.9.17 was never deployed (the next push to `main` cancelled its CI). What the program built and what is left is in
`docs/UPGRADE_PROGRAM.md`. Ad platform approvals are not usable until the owner registers the platform apps and enters
their id and secret in the console; return addresses are shown there. Also not tried against a real platform: ad
approval, lead pull over it, history import.

## 2026-12-12 — upgrade batch 1 (email studio, automation decisions, report filters, inbox reply)

Branch `feat/upgrade-batch-1` (combines #318 email, #319 automation, #320 reports, #321 inbox). Verified locally on the
combined head: `php artisan test` 2804 passed, Vitest 535 passed, lint/typecheck/build clean, 43 browser tests of the
changed screens passed. Not live until a release reaches `main` and its deploy is checked.

- Fixed: choosing an email template on a lead sent raw `{{placeholders}}` to the customer.
- Three additive migrations (`2026_12_12_1*`). New schedule: `leadflow:sweep-proposals`.
- Still open from the owner's request: custom agents, AI-drafted replies, MCP write/report tools and a setup screen,
  report file attachments in scheduled email, a home screen redesign.

## Last verified commit

`main` = `27846d1c8220d057bc22c62017b65d891b52a632` (tag `v0.9.23`), live since 2026-12-13. `develop` =
`c588c97`, the head that release merged.

`develop` is where development lands; `main` is releases only and is never touched by
development. Verify, do not trust:

```bash
git fetch origin && git log --oneline -10 origin/develop && git status
```

## v0.9.16 is LIVE (2026-12-07) — two things still open

Deploy production 47877084367 (manual dispatch, `b924b8f`) succeeded: `SMOKE: PASS` 9/0,
`FIRST_CLIENT_SMOKE=PASS`, migration `2026_12_06_100000_create_meta_deletion_requests_table` ran.
Live by curl ~18:00 UTC: `/`, `/pricing`, `/signup`, `/api/v1/public/plans` 200; `POST /api/v1/public/signup` 404;
random password-link token 404; `/api/v1/integrations/meta/webhook` 403 (was 404 before the release);
`/r/<random>` as WhatsApp returns the shared-report card.

1. **Mail, not proven working.** The deploy evidence shows 628 SMTP authentication failures in 7 days, the
   last at 17:20 UTC. `.env.production` was modified at 17:17 UTC and the new containers came up after
   17:20, so a new `MAIL_PASSWORD` may have fixed it. No send after the restart has been observed. Owner:
   confirm one real email arrives, or read `email_auth_failure` in the next deploy log.
2. **`RESTORE_CHECK=FAIL`.** `psql` lost the socket right after `pg_isready` succeeded. Likely cause (read from
   `scripts/restore-check.sh`, not reproduced): the postgres image's temporary init server answers on the
   socket and then restarts. Suggested fix: wait with `pg_isready -h 127.0.0.1`. Until it passes, the
   pre-deploy backup is not proven restorable.

The autopilot queue is empty. PR #298 (WSLA WhatsApp provider) is merged into `develop`, not released, and is not part of that queue.

## Disk on the VPS — cleared Nov 6, 2026

The v0.9.7 deploy was refused twice at 15G free. Every image was in use, so pruning images gave
back 0B; the space was the build cache (9.4G). The owner ran `docker builder prune -af` as root:
23G free. From v0.9.8 the deploy script empties the build cache itself when short of room (in
effect since the v0.9.9 deploy). Never `docker volume prune` on that server: thirteen volumes are
unattached and may hold another project's data.

## Release notes for the record

- v0.9.10 (`8471333`, #260): `mohtam:create-workspace`. **Run on production Nov 7, 20:18 UTC:**
  workspace `mohtam` ("شركة مهتم"), owner `admin@mohtam.pro`. Its setup email reached the `info@`
  inbox (not junk) two seconds later through the `*@mohtam.pro` catch-all, which therefore works.
  `MOHTAM_MARKETING_WORKSPACE=mohtam` was added to `.env.production` and deployed (run 42410866200:
  `active=3 marketing_workspace_set=yes`, smoke 9/9); `/api/v1/public/contact` now answers
  `form: true`. The owner chooses the password from the email; `mohtam-demo` stays active until the
  owner suspends it from the platform console (never delete).
- v0.9.11 (`dd2210d`, #262): phone navigation as an app. More is a sheet that rises from the bottom
  with every place as a card; a centre add-lead action; every screen fits a phone (tables that do
  not fit become cards, tab strips wrap, the pipeline shows one stage at a time, grids never exceed
  the screen). The mobile spec sweeps all 27 signed-in screens for page overflow and for anything
  that scrolls sideways; an audit of 39 screens passed on iPhone 14 WebKit and Pixel 7 Chromium.
- The "الريادة" company in screenshots and specs is the e2e fixture tenant, never production.
- v0.9.8 (`902dea8`) merged but never deployed: CI on main failed on one e2e spec. Shipped as v0.9.9.
  Tag `v0.9.9` was mis-pointed and corrected by the owner to `c3b99e8` on Nov 6.

## Proven live since v0.9.7

Stalled-email recovery: before the first scheduler tick the log read `sending=3 sent=99`; after it,
`sent=102` and no `sending`. The three `SendQueuedEmail / MaxAttemptsExceededException` entries
are the old ones and leave the 24-hour window on their own.

## Active pull requests

| PR | Branch | Title |
|---|---|---|
| ~~#277~~ | `feat/shared-report-branding` | Shared client report: save as PDF — CI 43307618260 all green; **merged into `develop`** 2026-11-12 23:14 UTC as `8934c53a6f8257f739e190ff50c71a58fa339a92`. Not released yet (goes in v0.9.16 with #278) |
| ~~#278~~ | `feat/share-link-preview` | Shared report links preview as their own report in WhatsApp — **merged into `develop`** 2026-11-13 06:22 UTC as `dbeee3746a79025cec680dd8a97ba3ac7932d1de`. Fourth run 43360944662 on `a5c2a40` (the owner's session moved `recursive_error_pages on;` to the `server` block, as diagnosed): Backend, Frontend, E2E green; the gate step printed `nginx -t` ok, `Mozilla/5.0 -> 200`, `WhatsApp/2.23.20 A -> 200`. Not released yet (v0.9.16). After the deploy: `curl -s -A 'WhatsApp/2.23' https://mohtam.pro/r/<40 letters>` must be 200 HTML with `og:title`, and `/` must stay 200 |
| ~~#281~~ | `feat/branded-email-templates` | Branded notification emails (alerts and digests) — CI 43368786468 on `f5ca35c` all green (Backend, Frontend, E2E, `CI result`); **merged into `develop`** 2026-11-13 07:15 UTC as `4636812cb5fa2a359066642830dbe1bbf4138cf5` (merge commit, head matched). Ships in v0.9.16; nothing to curl, confirm SMOKE only. The owner reviews the emails after the release |
| ~~#279~~ | `docs/state-v0-9-15-deploy-refused` | docs: v0.9.15 tagged, deploy refused; #278 diagnosis — CI 43336633449 all green; **merged into `develop`** 2026-11-13 02:05 UTC as `88c3171ee6cef8e983aaecbcea516c29b92716d3` |
| history #278 | `feat/share-link-preview` | The three failed gate runs before the merge, kept for the record: the "Front-door nginx config parses and answers" gate failed three times. Run 43314130596: an unquoted `{20,64}` cut the regex (`pcre2_compile() failed`), quoted in `afc7c93`. Run 43322641465: parsed, but WhatsApp got **502**. Run 43328611399 (`8c673d5`, `recursive_error_pages on` inside `@share_preview`, `resolver_timeout 3s`): Backend green, `nginx -t` ok, `Mozilla/5.0 -> 200`, `WhatsApp/2.23.20 A -> 502` again (`leadflow-api could not be resolved`, resolver 127.0.0.11 refused in a plain `docker run`). Diagnosis for the next attempt (not applied, the two repair attempts are spent): nginx decides whether a *second* `error_page` jump is allowed when it takes the *first* one, from the location that issues it — the `location ~ "^/(?:r|reports/share)/..."` block, where `recursive_error_pages` is still off — so setting it inside `@share_preview` is too late. Move `recursive_error_pages on;` to the `server` block (or into that regex location). The third attempt (`a5c2a40`) applied exactly this and passed |

```bash
gh pr list --repo digitalalharbi/leadflow-crm --state open
gh pr checks <number> --repo digitalalharbi/leadflow-crm
```

## Commands that verify

```bash
cd backend  && ./vendor/bin/pint --test && php artisan test
cd frontend && npm run lint && npm run typecheck && npm run test && npm run build
cd frontend && npm run test:e2e
cd frontend && npm run check:charts
```

Backend tests run against **PostgreSQL**, never SQLite — the app uses `jsonb`, `ilike` and
aggregate `FILTER`.

CI is `.github/workflows/ci.yml`: Backend, Frontend and End-to-end as three reusable workflows
with one verdict job. **Green means the code is sound**; nothing about a server, a secret or a
domain can make it red. `deploy-staging.yml` and `deploy-production.yml` run no tests and report
`NOT CONFIGURED` rather than failing when their host variables are absent.

## Outstanding work and blockers

**RESOLVED 2026-12-07 (history below): the dirty server tree no longer blocks deploys; v0.9.16 is live.**

**Was the top blocker — v0.9.15 deploy refused (owner-only, VPS side).** Deploy production run 43307147482 for
`1642a02` aborted at 2026-11-12 22:25 UTC in the step "Refuse a server whose working tree is not clean", exit 66,
before anything was fetched, built, migrated or restarted:

```
ABORT DEPLOY — the LeadFlow checkout is not clean:
     M docker-compose.production.yml
    ?? docker-compose.production.yml.bak-2026-11-10
```

**Re-run 43350989357 (manual `workflow_dispatch`, 2026-11-13 02:22 UTC) was refused again with the identical two lines** (exit 66, job 131644068906): nothing on the server changed between Nov 12 22:25 and Nov 13 02:22 UTC. Live at 02:30 UTC: `/` 200, `/pricing` 200, `/signup` 200, `/api/v1/public/plans` 200 JSON (`success: true`, starter/growth plans). Do not re-trigger the deploy again until the owner reports the tree clean. Someone edited `docker-compose.production.yml` on the server on Nov 10 and kept a `.bak` copy. CI 43307147615 on the same
sha is green. Production therefore still runs v0.9.14; curl at 22:45 UTC: `/` 200, `/pricing` 200, `/signup` 200,
`/api/v1/public/plans` 200, `POST /api/v1/public/signup` 404, random password-link token 404. The agent cannot run
anything on the VPS. The owner, on the server in `/opt/leadflow-crm`: `git diff docker-compose.production.yml` to see the
change; either put it in a commit on GitHub (a PR to `develop`, then a release) or discard it (`git checkout --
docker-compose.production.yml`), and remove the `.bak-2026-11-10` file; then re-run the deploy from this Mac:
`gh workflow run deploy-production.yml --ref main -f confirm=deploy`. Note that `.env.production` is where server-only
settings belong; the compose file is tracked and must match Git.

**Re-run 43391696556 (manual `workflow_dispatch`, 2026-11-13 08:27 UTC) was refused a third time with the SAME TWO lines** (exit 66, step "Refuse a server whose working tree is not clean"). The earlier record that "only the `.bak` file remains" was wrong: `gh run view 43391696556 --log-failed`, read at 10:10 UTC, prints at `08:27:06Z` both ` M docker-compose.production.yml` and `?? docker-compose.production.yml.bak-2026-11-10`. Nothing on the server changed between Nov 12 22:25 and Nov 13 08:27 UTC. Owner, on the server in `/opt/leadflow-crm`: `git diff docker-compose.production.yml` (keep the change in a PR to `develop`, or `git checkout -- docker-compose.production.yml`), remove or move the `.bak-2026-11-10` file out of the checkout, confirm `git status --porcelain` prints nothing, then from this Mac `gh workflow run deploy-production.yml --ref main -f confirm=deploy`. Do not re-trigger the deploy before that: three refusals say the gate is doing its job. Live at 10:05 UTC by curl: `/` 200 HTML, `/pricing` 200 HTML, `/signup` 200 HTML, `/api/v1/public/plans` 200 JSON (`success: true`, starter/growth), `POST /api/v1/public/signup` 404, random 48-char password-link token 404 — still v0.9.14.

**Run of 2026-11-13 13:10 UTC (scheduled agent):** no new deploy run since 43391696556 and no owner report that the server tree is clean, so the deploy was NOT re-triggered. #283 merged into `develop` as `0556aef1`. Live at 13:10 UTC by curl: `/` 200 HTML, `/pricing` 200 HTML, `/signup` 200 HTML, `/api/v1/public/plans` 200 JSON (`success: true`, starter/growth), `POST /api/v1/public/signup` 404, random 48-char password-link token 404 — still v0.9.14. The queue is otherwise empty until the owner clears the server tree (blocker above).

**Re-run 43677775379 (manual `workflow_dispatch`, 2026-11-15 04:40 UTC) was refused a FOURTH time with the SAME TWO lines** (exit 66, ` M docker-compose.production.yml` and `?? docker-compose.production.yml.bak-2026-11-10`; `gh run view 43677775379 --log-failed`). Nothing on the server changed since Nov 12. Still owner-only, VPS side: clean `/opt/leadflow-crm` as described above, then re-run. No new release (v0.9.16) is cut until v0.9.15 is live. No open PRs on GitHub; develop `b480d1d` is ahead of main `1642a02` by #277, #278, #281.

**Run 44878921861 (2026-11-21 07:09 UTC, `workflow_dispatch`) was refused a FIFTH time with the SAME TWO lines** (exit 66, ` M docker-compose.production.yml` and `?? docker-compose.production.yml.bak-2026-11-10`). Still owner-only: the server tree must be cleaned by the owner (commit/stash or restore the file, move the .bak out). Nothing was re-triggered and v0.9.16 was NOT cut (a push to `main` would start another refused deploy). Live by curl 2026-11-21: `/` 200, `/pricing` 200. Also open and outside the queue: PR #286 (`perf/horizon-max-processes`, base `main`, owner-authored, 2026-11-18) — not merged by the agent because it targets `main` directly, against the develop→main flow.

**Run 44884595936 (2026-11-21 08:22 UTC, `push` to `main` from the owner's #286 perf merge `5a30e26`) failed in the same step "Refuse a server whose working tree is not clean"** (sixth refusal, the first by push; `gh run view 44884595936 --log-failed`). Main is now `5a30e26` (v0.9.15 + #286), still NOT live; live is v0.9.14 (curl 2026-11-21 10:09 UTC: `/` 200, `/pricing` 200). Owner-only: clean `/opt/leadflow-crm` (`git checkout -- docker-compose.production.yml`, move the `.bak-2026-11-10` out), then `gh workflow run deploy-production.yml --ref main -f confirm=deploy`. v0.9.16 is not cut. #286 went to `main` directly, so `develop` lacks it: sync it into the v0.9.16 release.

**Run 46062095689 (2026-11-27 20:13 UTC, `workflow_dispatch` on `main` `5a30e26266b4a5419203c28b3751a08ba07f7d5a`, scheduled agent probe after six days with no deploy) was refused a SEVENTH time with the SAME TWO lines** (exit 66, step "Refuse a server whose working tree is not clean": ` M docker-compose.production.yml` and `?? docker-compose.production.yml.bak-2026-11-10`; `gh run view 46062095689 --log-failed`). Nothing on the server has changed since Nov 10. Live is still v0.9.14 (curl 2026-11-27 20:10 UTC: `/` 200, `/pricing` 200, `/api/v1/public/plans` 200). No open PRs; `develop` `ffc2f51` waits for v0.9.16 (#277, #278, #281, plus syncing #286 from `main`). Owner-only, on the server in `/opt/leadflow-crm`: `git diff docker-compose.production.yml` (keep it via a PR or `git checkout -- docker-compose.production.yml`), move the `.bak-2026-11-10` out of the checkout, `git status --porcelain` empty, then `gh workflow run deploy-production.yml --ref main -f confirm=deploy`. Agents: do not probe again before the owner reports the tree clean.

**#278 merged (2026-11-13 06:22 UTC, `dbeee374`).** The gate that refused it three times passed on the fourth run once `recursive_error_pages on;` sat at `server` level (`WhatsApp/2.23.20 A -> 200`). `develop` is ahead of `main` by #277 (save as PDF), #278 (share-link preview) and #281 (branded emails, merged 07:15 UTC); all three wait for v0.9.16, which is not cut until v0.9.15 is actually live — a push to `main` would start another production deploy that the dirty server tree refuses. **Release v0.9.16 after the deploy is unblocked**, then verify the crawler card live (see the #278 row). Live at 07:20 UTC: `/` 200, `/pricing` 200; no new deploy run since 43350989357.

**Sales funnel (#267, live since v0.9.12):** public `/pricing` (live plan catalogue, `GET /public/plans`), `/signup` as a
trial *request* (a demo lead through `/public/contact`), and `mohtam:demo-access` for the demo workspace. No public route creates a
company; `RealUseReadinessTest` pins it. `VERIFIED` by CI and by curl against production (see the release row above). `mohtam-demo` is
kept as the sales demo.

## التقرير النهائي لوكيل المتابعة — 2026-12-13

الطابور فارغ. المهمة المجدولة `mohtam-autopilot` تُعطَّل من جلسة المالك التفاعلية.

- **المُسلَّم:** الإصدارات v0.9.18 حتى v0.9.22، وآخرها حي على `bc7b789` (الأدلة في أعلى الملف).
- **غير مُثبت:** الربط بالموافقة مع منصات الإعلانات والمساعدين بحسابات حقيقية.
- **معطل:** بريد المنصة (فشل مصادقة SMTP، ولم يُرسَل شيء بعده).
- **للمالك فقط:** تدوير `MAIL_PASSWORD` في Hostinger وفي `.env.production` (السطر 131)؛ تشغيل `mohtam:demo-access` على
  الخادم؛ أسعار الباقات؛ دعوة الدخول عبر Google؛ قرار تعليق (لا حذف) مساحة العرض القديمة؛ وجهة النسخ الاحتياطي خارج
  الخادم؛ وأي أمر على الخادم.

Requirement status is [`docs/REQUIREMENTS_MATRIX.md`](REQUIREMENTS_MATRIX.md). The owner-only
items are [`docs/OWNER_ACTIONS.md`](OWNER_ACTIONS.md) and
[`EXTERNAL_SETUP.md`](../EXTERNAL_SETUP.md); the credential inventory — names only, never values —
is [`docs/SECRETS_INVENTORY.md`](SECRETS_INVENTORY.md).

`NEXT_SESSION.md`, `BUILD_STATUS.md`, `GAP_MATRIX.md` and `DESIGN_PROGRESS.md` are earlier
narrative snapshots — `NEXT_SESSION.md` is dated 2026-10-07 and describes pull requests up to #45
while the repository is past #235. **Read them for intent, never for current state.**

## Decisions that outrank a recollection

- `origin/develop` is where work lands; `origin/main` is releases only.
- **Tenant isolation is the product.** `tenant_id` on every customer table, a global scope plus
  policies, and a valid UUID from another tenant must still answer not-found. Every change touching
  a query, a route or a policy names the test that proves it.
- No secret value in any file, commit, log or document.
- A Saudi phone number written five ways is one lead; never weaken duplicate detection.
- Losing a lead always requires a reason.
- **One session, one branch, one worktree.** `~/Developer/leadflow-crm` is the primary clone and a
  concurrent session may be working in it — cut a worktree instead of sharing the tree.
- Stage only the files you changed, by explicit path.

## WSLA (واتساب الرسمي) — 2026-12-07

**#298 merged into `develop` 2026-12-07 19:11 UTC as `e7451a9f75dec90bc8e0178a8c1d32d6ec6f2259`** (head `b4a6b14` matched; Backend PHP 8.4, Frontend, E2E and `CI result` all green). Not released: not in v0.9.16; goes in a later release. WSLA as a third WhatsApp provider next to Meta Cloud and the mock. `IMPLEMENTED_NOT_VERIFIED`: built and proven against faked WSLA responses only. Sending, delivery-status polling, the secret-URL webhook (capture only: WSLA's payload shape is undocumented) and the settings switch are in; the reply-to-lead mapping waits for the live test in [`docs/WSLA.md`](WSLA.md). Locally 53 unrelated tests fail on PHP 8.3 (`SerializesModels` readonly error); the set is identical with and without this branch, CI runs PHP 8.4.

## 2026-12-11 — open work and what is proven

- **#302** (platform settings centre) merged into `develop` as `eca2748`. Its Backend run failed Pint on one import
  line; **#303** (`2ee613b`) fixed that. PHPUnit then showed three failures from the same change: `apply()` reset every
  registered config path on each queue job, erasing config set after boot (two `FollowUpPlannerTest`), and one test sent
  an empty string the framework turns into `null`. **#304** fixes both; Backend, Frontend green, E2E running at the time
  of writing. Until #304 merges, Backend on `develop` has those three failures.
- **#305** (date filter, Reports) is stacked on that; its Backend failure is the same three tests, not its own.
- `restore-check.sh` now waits on `127.0.0.1` with a bounded loop and a real query before restoring into the disposable
  container. `IMPLEMENTED_NOT_VERIFIED`: it needs one run on the server (`RESTORE_CHECK=PASS` in a deploy log).
- Repository posture read on 2026-12-11: public, no rulesets, branch protection not readable with the session's token.
  No tracked secret values (test dummies only) and no workflow that calls the Anthropic API.
- Production is still v0.9.16. Settings centre, date filter and the restore fix are not released.

## Safe next actions

Superseded on 2026-12-13 by the section at the top; only the mail item is still open.

1. Owner: confirm one real email arrives, or read `email_auth_failure` in the next deploy log.
2. Fix `RESTORE_CHECK=FAIL` (suggested: `pg_isready -h 127.0.0.1` in `scripts/restore-check.sh`) on its own branch; not part of the `mohtam-autopilot` queue.
3. #298 (WSLA) waits on `develop` for a release the owner asks for. The autopilot queue is empty.

## Autopilot queue closed — 2026-12-20 (التقرير الختامي)

- v0.9.23 (main `27846d1c`, #346, tag `v0.9.23`) — LIVE_VERIFIED: deploy run 49119670356 succeeded; serving 27846d1c, `FIRST_CLIENT_SMOKE=PASS`, `RESTORE CHECK: PASS`, `SMOKE: PASS` 9/0; `/` and `/api/v1/public/plans` answer 200 (checked 2026-12-20).
- #344 (docs) and #345 (Saudi wording) merged before the release.
- Mail still failing: `email_auth_failure count=642 sent_after=0` — owner-only (MAIL_PASSWORD).
- Owner-only items: rotate MAIL_PASSWORD; `mohtam:demo-access` on the VPS; plan prices in the console; Google sign-in invitation; old demo workspace decision; off-server backup destination; any VPS command.
- Queue is empty. The owner's interactive session disables the `mohtam-autopilot` task (refused when unattended).

## تقرير نهاية قائمة الـautopilot — 2026-12-20

- القائمة منتهية: #344 و#345 مدموجان في develop (2026-12-13). الإصدار v0.9.23 (`27846d1`) نُشر بنجاح (Deploy production، push، نجاح 2026-12-13).
- إصدار لاحق: `main` = `314f9d8` (#359، 2026-12-20) نُشر أيضاً بنجاح في Deploy production؛ `https://mohtam.pro/` يعيد 200 (فحص curl). لم يُعاد فحص FIRST_CLIENT_SMOKE وRESTORE CHECK في هذه الجولة (لم تُقرأ سجلات النشر).
- للمالك فقط: تدوير MAIL_PASSWORD (Hostinger و`.env.production` السطر 131)، وتشغيل `mohtam:demo-access` على الخادم، وأسعار الباقات، ودعوة Google، وقرار تعليق مساحة العرض القديمة، ووجهة النسخ الاحتياطي خارج الخادم.
- المهمة المجدولة `mohtam-autopilot` تُعطَّل من الجلسة التفاعلية للمالك (التعطيل مرفوض في التشغيل غير المراقب).
