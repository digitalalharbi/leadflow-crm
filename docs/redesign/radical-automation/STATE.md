# M9 radical-automation-settings — resume state

Lane: Automation / Agents / ConnectAssistant and Settings / Users / Profile. Branches `feat/radical2-automation-*`, migration prefix `2026_12_27_80`. Status of everything below: `IMPLEMENTED_NOT_VERIFIED` (CI is the arbiter; nothing verified on production).

## Merged
- #595 automation overview as one board (ring, eight tiles with change pills, one switchable chart); rules board with state chips and ready-made rules.

## Open
- #608 users: invitations on the team board, user form as a three-step `Sheet`; `AutomationBoard.test.tsx`.
- #611 run history as cards with a four-stage track (event, condition, action, result) and a retry track; `RuleCard` on the shared `BoardCard`.
- #612 profile hero (avatar, verified mark, role, quick away choices).
- #613 connect-assistant as a card with read / read-and-edit chips and the four things that wait for approval.

## Next, in order (one PR each)
1. Rule editor as a step designer (event, condition, action, wait) with an impact preview that sends nothing; update `e2e/specs/automation.spec.ts` in the same branch.
2. AI suggestions with evidence and human approval.
3. Agents page.
4. Settings home cards, permission matrix as role cards, clear save results.
5. Router inventory of detail pages; add rows to `docs/redesign/MATRIX.md`.

Evidence: screenshots in `docs/redesign/automation-settings/` (before-* from develop, after-* from each branch; seeded e2e fixtures, local sample run rows).
