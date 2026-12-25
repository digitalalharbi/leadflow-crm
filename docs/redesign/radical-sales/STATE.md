# M5 radical-sales: resume state

Status of everything here: IMPLEMENTED_NOT_VERIFIED (nothing is deployed; no live look). Backend untouched in every slice.

## Merged into develop
- #609 leads board, my-day, tasks board, visits, follow-ups, hold timer.
- #636 managers assign a task from its card (server-checked, tenant-scoped), board flags kept, after screenshots.

## Slice 3 (branch `feat/radical2-sales-3`)
- `/work` (`frontend/src/pages/Work.tsx`): the lead is one reason -> decision card (what happened on the left, the move in the state's colour on the right), the pulse is a ring with `MetricPill` links, and the queue behind it is a `BoardGrid` of `BoardCard`s (name, urgency mark, rank reason, the move, open lead). The three-column layout with a scrolling rail is gone. Test ids kept: `work-card`, `work-action`, `work-urgency`, `work-reason`, `work-rank-reason`, `work-lead-name`, `work-skip`, `work-contact`, `work-open-lead`, `work-empty`, `queue-item-*`, `outcome-*`.
- Lead detail (`LeadWorkBoard`): opportunity, appointments, tasks and communication (calls) are four cards in one `BoardGrid`; the selected card opens its own panel below it (`lb-card-*`, `lb-panel-*`). The board opens on what needs the rep (a late task, else the next visit, else the first card). Opportunity is left out for a project without the real-estate template, as before. The existing panels (`opportunity-card`, `appointments-panel`, `lead-tasks`, `calls-panel`) are unchanged inside it; `e2e/specs/lead-detail.spec.ts` now opens each card first.
- Tests: `Work.test.tsx`, `LeadWorkBoard.test.tsx`.

## Not done / next
- Messaging stays its own composer above the board (channel state lives in the page); the communication card scrolls to it.
- Notes and follow-up detail cards in the lead page still use `DetailCard`.
- Live look, desktop/phone signed in on production: not done.
