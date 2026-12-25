# radical-integrations (M3) — resume log

Branch `feat/radical2-integrations`. Status words per CLAUDE.md; nothing here is LIVE_VERIFIED.

## Tracking journey batch (`feat/radical2-tracking-journey`) — IMPLEMENTED_NOT_VERIFIED
- Every lead number in the links analytics (centre funnel, trend rows, the analytics drawer, the unknown pill) opens `/leads` with the same link, period and funnel step; `LeadQueryBuilder` filters `tracking_link`, `touch_channel`, `touched`, `funnel` use `LeadFunnel::stages()` so list total equals the card (`LinkNumbersOpenTheirListsTest`).
- The weakest link and campaign are judged on the server (`LinkCentre::weakest`) from every link of the workspace, not the loaded page; action: leads list, analytics, fix destination, pause (two-step). Paused links are never named; nothing is invented when nothing is weak.
- Isolation: `test_another_workspaces_link_opens_nothing_here_and_its_leads_are_never_listed`; weakest: rival workspace gets `weakest.link = null`.
- Shots 390/320 before/after in `qa/` (`*-tracking-board-*`, `*-analytics-drawer-*`, `after-weakest-panel-*`, `after-leads-deeplink-390`), seeded e2e DB, not production. Not seen on Nasl/Rawaq; nothing run against a real platform.

## Open
- #603 slice 1: command centre + data-quality board.
- Slice 2 (same branch, pushed after #603): tests for FailuresDrawer, AttributionBoard, ConnectWizard, SyncLog; linked accounts and capability marks on each card; opportunity/won stages in the attribution chain (`stages` in `/tracking/attribution/coverage`); project chips scoping the attribution board and the wizard.

## Merged / open
- #603 merged (slice 1). #620 (`feat/radical2-integrations-2`): slice 2 + honest reasons + project-scoped intake; Backend and Frontend CI green on 1d91233b.
- Phone header: five tiles in two columns, last one full width (this commit).

## Screenshots
`after-*.png` (390 and 1440: integrations, attribution tab, data-quality) were taken from a static `vite build` + `vite preview` against the e2e seed (`/tmp/radint_shots.sh`). `before-*.png` need a build of the parent of #603's merge (`fffdf7b7`); the first attempt was OOM-killed (rc=137), a retry is queued behind `/tmp/heavy.lock`. Until `before-*.png` exist here, the visual diff is not proven.

## Not done / next
- Nothing tried against a real platform.
- Per-platform reasons cover only what the hub tracks (app not registered, grant ended, re-approval, expiring, retry wait, paused); no scope-missing reason is tracked, so none is shown.

## Local gotcha
The shared vendor copy's composer autoload can point at another agent's tree; fix the `$baseDir` lines in `vendor/composer/autoload_*.php` of your own copy before running PHPUnit. A `vite preview` started inside a flock job keeps the lock alive: kill it by pid.

## 2026-12-25 update (slice 3)
- Merged: #603 (5940a372), #620 (1d91233b). Open: #642 (`feat/radical2-integrations-3`).
- Screenshots: 390 and 1440 before/after; 320 dark RTL and 768 dark LTR after (no horizontal overflow, scrollWidth delta 0).
- 768 header showed an empty cell after the fifth tile; CommandHeader now uses flex-wrap with grow so rows fill. The 768 shots predate that fix and need a re-shoot.
- Named limitation: the server tracks no OAuth scopes, so a "missing permission" reason is not shown (it would be invented). Needs scope tracking on the connection first.

## 2026-12-25 update (slice 4)
- Header: rows fill with no empty cell (re-shot at 768 dark LTR and checked by eye).
- Open overlays shot with fixture responses (the e2e seed has no failing channel, no ready app): failures drawer, sync log, wizard (approve, awaiting) at 320/390/768/1440, dark, RTL and LTR: `after-open-*.png`; horizontal overflow 0 in all 32.
- Defects found by eye and fixed: wizard step labels clipped to "1 A..." (now only the current step shows its label, others a number with a title); awaiting-app state had its icon pushed to the side (icon above text); sync log clipped the channel name at 320 (kind label hidden below 420px); a single sync-health card took a third of the drawer at 1440 (auto-fit grid).
- CSV import column mapping was a native dropdown per column; now chips per column (ImportModal.test.tsx).
- MATRIX.md / matrix-evidence.json: /integrations (+3 tabs) and /data-quality filled in.
- Named blocker: OAuth scope tracking does not exist, so no "missing permission" reason. Needs a backend slice (store granted scopes on the connection at callback, compare to the platform's required scopes).
- Still open: no live evidence; e2e (Playwright) is skipped on feature PRs by design.

## 2026-12-25 update (slice 5, PR #666)
- Backend: granted OAuth scopes recorded at approval (config.granted_scopes, names only, no migration); hub returns missing_scopes (list, or null when the platform never said). Card shows "not granted: ..." only when something is missing. Accounts approved before this release stay unknown until approved again.
- SheetSources test added (tab and project chips, selection sent).
- Evidence for /integrations and /data-quality restored in matrix-evidence.json (an M4 placeholder had replaced it).
- Out of this lane, found by grep and left to the tracking owners: ChoiceSelect dropdowns remain in tracking (AttributionPanel, DestinationsPanel, LinkWizard) and form builder (DesignPanel, ThanksPanel).

## 2026-12-25 update (slice 6, tracking legacy and verdicts)
- Merged: #653, #666, #679. New branch `feat/radical2-tracking-legacy`.
- Legacy data: older destinations (null counts, credential list, events, config), forms saved before the design or thanks step existed (empty or partial design/settings, a colour no longer in the palette, a non-numeric redirect delay) and older workspaces' option lists now open without error and read "—" where nothing was counted. Forms are normalised once (`withDesign`, `withSettings`) at the builder and again inside the Design and Thanks panels. Tests: DestinationsPanel.legacy, LinkWizard.legacy, LegacyForm.
- Functional gap closed (spec section 4B, links and forms): link and project analytics now separate what the page said (form_submit) from the SERVER's verdict per submission: new customer, returning customer joined to their lead, same submission sent twice, refused; plus acceptance and returning rates. A link from before the verdict trail shows "—", not a rate. Backend `LinkAnalytics`; drawer strip `analytics-verdicts`. Isolation test: `LinkAnalyticsTest::test_another_workspaces_verdicts_never_reach_this_links_counts`.
- Open: verified inbound WhatsApp messages are not tied to the link that started them (a WhatsApp tap stays a "start", never a message); no 390/320 tracking shots (lock queue blocker); no live evidence.

## 2026-12-25 update (slice 7, WhatsApp message vs tap, branch feat/radical2-wa-ref)
- Found by reading the code: reference matching already existed (WhatsappLedger: link ref, landing-page ref, provider referral; WhatsappMetrics; tests). What was missing: link and project analytics never showed the messages that really arrived, and the ledger keyed a sender on raw digits, so one Saudi number written five ways counted as five senders.
- Done: `LinkAnalytics.counts` gets `whatsapp_messages`, `whatsapp_conversations`, `whatsapp_senders` from the same `WhatsappMetrics` logic (null = no WhatsApp connection, shown "—"); the drawer shows taps, messages and conversations apart. `WhatsappLedger` keys the sender on the normalised number. No migration. Old rows keep the old key, so a sender seen before this release and again after counts twice in unique senders until the period rolls off.
- Tests (provider faked, nothing sent): five spellings = one sender and one conversation on the link; analytics count messages apart from taps and read null with no connection; another workspace's message repeating this link's reference is unattributed and never counted (`test_another_workspaces_message_with_this_links_reference_is_not_attributed_to_it`).
- Local note: a webhook message from a number that already has a lead hits the PHP 8.3 `SerializesModels` error here (CI runs 8.4), so the one-lead-per-number proof stays on the existing contact test, not on the webhook path.
- Screenshots 390/320 before (develop) and after (this branch) for /tracking, /integrations, /data-quality via qa-small.sh: docs/redesign/radical-integrations/qa/. /tracking opens on its Destinations tab (empty state) in the seeded data; no horizontal overflow seen by eye. The analytics drawer was not shot.
