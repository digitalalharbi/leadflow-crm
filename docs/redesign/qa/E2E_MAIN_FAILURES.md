# E2E on `main` baee94b9 (#589): 24 failures, classified

Source: the CI log of the push to `main` (1232 passed, 24 failed, 65 skipped). The 24 are 14 specs; the four
cross-browser failures repeat on firefox, webkit, mobile-safari and mobile-chrome. Classification is read from
the failing locator against the source on `develop` 2add5a6d (after #599, #603, #604, #606). "Verified" means the
spec was run on this branch against a real API and SPA; until a line says so it is a reading, not a proof.

| Spec | Failing step | Cause | Class | Fix |
| --- | --- | --- | --- | --- |
| campaigns.spec:48 | `ad-connections` / `connect-x` | #603 rebuilt integrations as tiles + a drawer; the spec was already rewritten there | stale spec, already fixed on develop | none (re-run to confirm) |
| connect-sources.spec:34, :41 | `account-meta`, `account-tiktok` | same #603 rebuild; `openChannel` fixture and spec already rewritten | stale spec, already fixed on develop | none (re-run to confirm) |
| whatsapp.spec:71, :86, :96, :143 | `conversation` not found | the lead screen opens on the contact's one timeline (communications lane); WhatsApp is the `tab-whatsapp` tab | stale spec | `openConversation()` presses the tab first. The screen is right: one timeline first is the design |
| tracking-hub.spec:16 | `wizard-form` | link wizard destination step is now `DestinationFields` (`dest-type`, `dest-form-pick`, 9efb7acf) | stale spec | pick the page with `dest-form-pick` |
| tracking.spec:35 | `wizard-mode-redirect` | same rewrite: a web destination is `dest-type=web` + `dest-url`, and goes only to an approved host (`dest-approve`) | stale spec | choose `web`, fill `dest-url`, approve the host when the wizard asks |
| partners-qr.spec:12 | `save-link` disabled | a new link must now say where it sends people (`destinationProblem`); the spec never chose one | stale spec | choose a WhatsApp destination and number before saving |
| critical.spec:84, safari.spec:147 (x5 browsers), notifications-reports.spec:94 | `shared-exec_marketing` hidden | passes on develop 2add5a6d without any change here (the reports board work in #604); not reproducible | fixed on develop | none; Chromium run: pass. firefox, webkit, mobile-safari and mobile-chrome cannot be installed here (download blocked), so CI is their arbiter |
| route-sweep (320, 390, 1366): /automation | console error | passes on develop (#599/#604 era) | fixed on develop | none |
| route-sweep: /follow-ups | `GET /api/v1/tasks` answers 422 | **real defect.** `fetchTasks({mine: true})` put `mine=true` in the query; the server's `boolean` rule accepts 1/0 only (curl: `mine=true` 422, `mine=1` 200). The "due today / overdue tasks" strip on the follow-ups screen never loaded | real regression (screen) | `taskQuery()` sends 1/0; unit test `tasks.test.ts` |
| route-sweep: /emails | `Blocked script execution in 'about:srcdoc'` | the email preview is a sandboxed iframe by design with no script in its HTML (checked via the preview endpoint). The message comes from Playwright's tracing recorder: with `--trace off` /emails is silent, with tracing on it logs twice | test harness artifact, not a screen defect | the sweep ignores that one message, with the evidence in a comment. Sweep also now names the failing URL of a "Failed to load resource" line and keeps 10 lines of each failure (before: 3, which hid both causes) |

## After merging develop 5613c2ad

d314dcb0 (merged on develop meanwhile) fixed three of the same causes independently and identically: `fetchTasks` sends `mine` as 1, partners-qr and tracking choose a destination (`dest-type-web`, `dest-approve`), and the route sweep ignores the sandboxed preview message. Those files take develop's version. What this PR still adds: whatsapp.spec (open the WhatsApp tab), tracking-hub.spec (`dest-form-pick`), and sweep diagnostics (the failing URL of a "Failed to load resource" line, ten lines per failure instead of three).

## Verified here (before that merge, on develop 2add5a6d) (Chromium, preview build of this branch, own API and database, serialized under /tmp/heavy.lock)

- campaigns.spec, connect-sources.spec, partners-qr.spec: 19 of 19 pass.
- route-sweep.spec: 7 of 7 pass (320, 390, 1366, rep and finance at 390, owner console at 320/390/1366).
- whatsapp.spec: 8 of 9 pass, including the four that failed on main. The ninth, "a reply delivered by webhook shows up on the lead", cannot pass in this environment: the machine has PHP 8.3 and the inbound handler hits `Cannot initialize readonly property LeadEvent::$lead from scope LeadSignal` (the 8.3 `SerializesModels` problem already recorded in PROJECT_STATE; CI runs 8.4). The test's own change (open the WhatsApp tab) is the same one the passing four use.
- tracking-hub.spec:16: runs through form design, the five-step wizard with the new destination step, and the stranger's landing page; it stops at the landing submit (`landing-thanks`) for the same PHP 8.3 reason (lead creation event). The destinations test in the same file passes. tracking.spec:35 passes.
- Not run here: Firefox, WebKit, mobile-safari, mobile-chrome (browsers cannot be downloaded in this environment).

## What this does not prove

The two PHP 8.3 specs are decided by the PR's CI on 8.4. The 24 failures were one run; nothing here replaces the CI run of the release branch.
