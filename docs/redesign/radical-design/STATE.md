# Lane M1 (radical-design) — resume note

Status words: IMPLEMENTED_NOT_VERIFIED unless stated. Backend untouched by this lane.

## Merged into develop
- #587 shared library: BoardCard/BoardGrid, StatusMark, MetricPill, Sheet, PlatformChips (import by path, NOT from the ui barrel: mobileLeadImports forbids components/charts), EmptyState `next`.

## Merged: #606 (shells, one card, guards, adoption)

## Open: branch feat/radical2-design-slice2 (header fits 1024/320, notifications cards, profile identity, settings home on BoardCard)

## Previously (now merged in #606)
- Shells: PlatformShell (owner console) separate from WorkspaceShell; short Topbar; HeaderControls; integrations under sources.
- StateFlowCard now wraps BoardCard (one card).
- Guards: navigationParity, publicChrome, routerInventory (+ .map routes, /platform/:section, /platform/companies/:id), design-sweep spec.
- DesignSystem reference page shows the decision-board kit.
- Screenshots: docs/redesign/radical-design/*.png (platform, dashboard, dev-design-system, pricing at 390/1440).

## Slices: #641 (header, notifications, settings home, Login chooser, tap-target floor), #647 (form versions on BoardCard)

## Next
1. Adopt PlatformChips/MetricPill in real pages (platform QueueBoard/OrganizationsBoard, reports/campaign platform filters).
2. Rebuild with the kit: settings, users/roles, audit, notifications, profile, onboarding, error pages, landing/forms builder.
3. Run the design sweep (Chromium only; WebKit download is blocked by the proxy).

## Machine notes
2 CPUs; run heavy jobs under `flock /tmp/heavy.lock`, one at a time. Scratch DB leadflow_r2design must be dropped when done.
