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
| critical.spec:84 and safari.spec:147 (x5 browsers), notifications-reports.spec:94 | `shared-exec_marketing` hidden | see below | see below | see below |
| route-sweep.spec (320, 390, 1366) | `/automation`, `/follow-ups`, `/emails` raise console errors | see below | see below | see below |
