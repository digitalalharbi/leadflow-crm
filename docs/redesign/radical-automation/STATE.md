# M9 radical-automation-settings — resume state

Lane: Automation / Agents / ConnectAssistant and Settings / Users / Profile. Branches `feat/radical2-automation-*`, migration prefix `2026_12_27_80`.

## Merged
- #595 automation overview as one board (ring, eight tiles with change pills, one switchable chart) and rules board with state chips + ready-made rules.

## Open (this PR)
- Users: invitations merged into the team board (invited chip + dashed cards), user form as a three-step `Sheet` (who, access, routing) instead of one scrolling modal.
- `AutomationBoard.test.tsx` (drill, change-pill direction, chart chips, period).

## Next (not started)
1. Automation: history tab as run timeline with stages and retry; rule editor as step designer (event, condition, action, wait, branch) with impact preview; AI suggestions evidenced + approvable.
2. Agents page and ConnectAssistant: approval-first cards.
3. Settings home: role/action cards, permission matrix as role cards, clear save results.
4. Profile.
5. Router inventory of detail pages; add rows to docs/redesign/MATRIX.md.

Evidence: screenshots in `docs/redesign/automation-settings/` (before-* from pre-#595 develop `ea26db76`, after-* from the branch; seeded e2e fixtures).
