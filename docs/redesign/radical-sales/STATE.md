# M5 radical-sales: resume state

Status of everything here: IMPLEMENTED_NOT_VERIFIED (nothing is deployed; no live look). Backend untouched in every slice.

## Merged into develop
- #609 leads board, my-day, tasks board, visits, follow-ups, hold timer.
- #636 managers assign a task from its card (server-checked, tenant-scoped), board flags kept, after screenshots.

## Slice 3 (branch `feat/radical2-sales-3`)
- `/work` (`frontend/src/pages/Work.tsx`): the lead is one reason -> decision card (what happened on the left, the move in the state's colour on the right), the pulse is a ring with `MetricPill` links, and the queue behind it is a `BoardGrid` of `BoardCard`s (name, urgency mark, rank reason, the move, open lead). The three-column layout with a scrolling rail is gone. Test ids kept: `work-card`, `work-action`, `work-urgency`, `work-reason`, `work-rank-reason`, `work-lead-name`, `work-skip`, `work-contact`, `work-open-lead`, `work-empty`, `queue-item-*`, `outcome-*`.
- Lead detail (`LeadWorkBoard`): opportunity, appointments, tasks and communication (calls) are four cards in one `BoardGrid`; the selected card opens its own panel below it (`lb-card-*`, `lb-panel-*`). The board opens on what needs the rep (a late task, else the next visit, else the first card). Opportunity is left out for a project without the real-estate template, as before. The existing panels (`opportunity-card`, `appointments-panel`, `lead-tasks`, `calls-panel`) are unchanged inside it; `e2e/specs/lead-detail.spec.ts` now opens each card first.
- Tests: `Work.test.tsx`, `LeadWorkBoard.test.tsx`.

## Slice 3b (same branch): phone first and the rest of the lead page
- `ReasonDecision` (`components/work/ReasonDecision.tsx`) is the one "what happened -> decision" block; `Work`, `MobileWork` and the `MobileLeadScreen` header use it (stacked on phones). Test ids kept: `work-reason`, `work-rank-reason`, `work-action`, `mobile-next-action`, `mobile-why-now`.
- Phone lead screen: the secondary sheet now holds `LeadWorkBoard` (same four cards as desktop) instead of the old calls and appointments panels.
- Messaging channels (timeline, WhatsApp, email) are `BoardCard`s (`messaging-card-*`, grid `messaging-tabs`); the composer panels under them are unchanged.
- Notes and follow-ups are `LeadNotesBoard` (`nb-card-*`, `nb-panel-*`, `nb-add-note`); `notes-list` stays visible by default.
- Tests: `ReasonDecision` covered through `Work.test.tsx`, `LeadNotesBoard.test.tsx`. Typecheck, lint, i18n and 48 Vitest files (224 tests) on the touched folders pass locally.
- Screenshots 320/390/768/1440, dark LTR at 390 and 1440, in `docs/redesign/sales/`.

## Sales routes against section 9 (evidence in `docs/redesign/matrix-evidence.json`)
- Mine, done: `/work`, `/leads/:id`, `/leads`, `/pipeline`, `/my-day`, `/tasks`, `/visits`, `/follow-ups`.
- Handed over: `/inbox` to M6 (communications), `/data-quality` to the reports lane, units, deals and partners to the property lane.

## Not done / next
- E2E specs are not run on feature PRs; `lead-detail.spec.ts` and `activities.spec.ts` are updated but run only on develop or a release PR.
- Live look, desktop/phone signed in on production: not done.
