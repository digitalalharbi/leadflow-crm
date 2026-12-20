# AGENTS.md — rules for any agent working in this repository

`CLAUDE.md` is the session bootstrap and outranks this file where they differ. This file holds the three standing
rules of the upgrade program in one place, for agents that read `AGENTS.md` first.

## 1. Design constitution

CampaignsHub is the reference for maturity (function, design, engineering), not a style to imitate by hand.

- **One shared component per kind of board.** Funnel, ranked ring with table, trends with change pills and filter chips
  live in `frontend/src/components/boards/` (`FunnelBoard`, `RankedRingBoard`, `TrendsBoard`, `ChangePill`,
  `FilterChips`, `Hint`); loading and error states use `PendingBlock` from `components/ui`. A screen that needs one of
  these uses it. It does not draw its own.
- **Structure, not decoration.** Merge stacked blocks into one interactive board and cut height and text; adding a bar
  or an icon to the old layout is not a redesign.
- **Little text.** Short Arabic labels in the Saudi white dialect. A note becomes an icon with a tooltip.
- **No dropdowns or select lists.** Every choice is a visible option chip and every change a named step.
- **Stable dimensions.** Long names are clipped with an ellipsis and the full name is on hover; no page-level horizontal
  scroll (fix the shared component, never hide the overflow); matching cards share a responsive grid so they are equal.
- **Absent data is never zero.** No value reads "—", not `0` and not a decline. A measured zero with spend reads `0`.
- **Everything works in** Arabic RTL and English LTR, light and dark, on a phone first.
- **Nothing a tenant brands is hard-coded.** Name, logo, colours and support details come from the API.

## 2. Data integrity

- `App\Domain\Leads\LeadCounters` is the single definition of every lead number (open, hot, awaiting contact, overdue,
  needs follow-up, needs human, priority, unassigned, interested, wrong fit, attention). A number on a card, in a
  digest, in a report or on a dashboard uses it, and **the card's count equals the list it opens**: link to the matching
  `?view=` list.
- Lead counts, automation events and follow-up tasks are different things. Never add them together or show one as another.
- Response-time and first-contact metrics exclude history imported from elsewhere (`LeadCounters::liveSql()` or
  `history_imported_at is null`).
- Date, project, workspace, source and owner filters are enforced on the server, in the query, not only in the screen.
- A metric computed as a cohort (leads that arrived in a period and what they reached) says so and is not linked to a
  current-state list.
- Tenant isolation is the product: every change to a query, route or policy names the test that proves one tenant cannot
  see another's data. A Saudi phone number in any format is one lead. Losing a lead always needs a reason.
- Every analytical component is shared by the internal screen, the live report and the saved report, registered once in
  `ReportTemplates::components()`, and can be shown, hidden and reordered from the report settings. Hiding is applied to
  the data the server sends, not only on screen.

## 3. Parallel development

- One session, one branch, one worktree: `git worktree add ../<name> -b <branch> origin/develop`. Independent tracks run
  in parallel; waiting for CI on one never stops the others.
- Stage files by explicit path only. Never `git add .`, never force-push, never rewrite remote history, never delete a
  branch. Merge the base into a branch, do not rebase it.
- `feat/*` or `fix/*` → pull request → CI → `develop` → release pull request → `main`. Merge only when Backend, Frontend and
  End-to-end are green on the exact head, pinned to that sha. Pushing a newer head cancels CI on the old one, so a
  "CI result" failure with End-to-end "cancelled" is not a real failure.
- Tests use fake providers only. Nothing sent from a test, a demo or an automation test reaches a real customer.
- Done means it works, is tested and is verified on production; otherwise say how far it got in the status vocabulary of
  `CLAUDE.md`. Never write "deployed" or `LIVE_VERIFIED` without evidence.
