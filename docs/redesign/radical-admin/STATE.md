# radical-admin (M2) — resume state

Updated 2026-12-25. Nothing here is LIVE_VERIFIED.

## Merged
- #588 platform console as routed boards, connection state kit (merged into develop).

## Open
- #594 `feat/radical2-admin-2`: service centre, usage and AI quotas, filterable audit, app cards with drawer.
- slice 3 `feat/radical2-admin-3`: plans cards + 4-step confirm sheet, access cards, security card, queue pills, platform health (`GET /super-admin/service-health`), tests (`PlatformControlBoards.test.tsx`, `ServiceHealthBoardTest`), `MATRIX-platform.md`.

## Next
1. Reconcile `components/status` StateFlowCard with M1's extended BoardCard (mark, subtitle, badge, active, onOpen, as) once pushed: thin wrapper, keep testids and ConnState tones.
2. Before/after screenshots at 390 and 1440 for every route in MATRIX-platform.md.
3. PlatformSettings restyle, support sessions, platform login/access pages, confirm step for access change.
4. Dedicated PlansManager and access matrix tests.

## Tenant isolation proofs
- PlatformUsageAndAuditBoardTest::test_a_company_user_gets_404_on_the_usage_board_and_the_trail
- ServiceHealthBoardTest::test_a_company_user_gets_404_on_the_service_health_board
- Cheap company id source for sweeps: GET /api/v1/super-admin/tenants (owner only).
