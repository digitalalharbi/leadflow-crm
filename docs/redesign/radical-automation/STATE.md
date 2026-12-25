# M9 radical-automation-settings — resume state

Lane: Automation / Agents / ConnectAssistant and Settings / Users / Profile. Branches `feat/radical2-automation-*`, migration prefix `2026_12_27_80`. Status of everything below: `IMPLEMENTED_NOT_VERIFIED` (built and tested here; not seen on production).

## Merged into develop
- #595 automation overview as one board; rules board with state chips and ready-made rules.
- #608 users: invitations on the team board, user form as a three-step `Sheet`.
- #611 run history as cards with a four-stage track and a retry track; `RuleCard` on the shared `BoardCard`.
- #612 profile hero (avatar, verified mark, role, quick away choices).
- #613 connect-assistant as a card; read / read-and-edit chips; the four things that wait for approval.
- #615 rule editor step rail (event, condition, action, wait) and #639 the editor as a step-by-step `Sheet` (`Sheet` can be followed from outside: `index`, `onIndexChange`, `wide`, `footerExtra`, `hideDone`, `dots`).
- #616 agents board; #617 `ProposalCard` on `BoardCard`; #618 role cards and named save results.

## This slice (feat/radical2-automation-11)
- M10 sweep fixes: tap targets of at least 28px (data quality, tasks board, notification setup and open) and full `title` on clipped text (rule card, automation board, routines, run and retry lines, profile session user agent).
- Screenshots 320 / 390 / 1440 (and 768 where listed) light and dark, Arabic RTL, in `docs/redesign/automation-settings/after-<page>-<width>[-dark].png`; `before-*` at 390 and 1440 from develop before the lane.
- `matrix-evidence.json` rows for the pages above.

## Not done / honest gaps
- English LTR shots; 768 shots only where the file exists; `before` shots exist only at 390 and 1440.
- e2e (`automation.spec.ts` and friends) updated but not run locally; CI skips them on feature PRs.
- The tracking health tab heading clip from the sweep was not located in code.
- Screens of the team lane outside `/users` and `/access` (invitation acceptance, platform console) were not rebuilt.

Evidence method: scratch database seeded with `leadflow:seed-e2e`, Playwright against the Vite dev server, one route per process.
