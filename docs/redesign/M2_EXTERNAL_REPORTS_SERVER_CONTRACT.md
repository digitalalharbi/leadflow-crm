# External reports: server contract for an agent with PHP (from M2)

Written without PHP (packagist refused, PHP 8.4 absent); nothing here is implemented or tested. Every path and name below was read from `develop` on 26 Dec. The SPA side is done (#854): every registered section needs a name in `share.section.<key>` in `ar.ts` and `en.ts`; `frontend/src/test/reportSectionsContract.test.ts` fails otherwise, so add both names in the same PR.

## 1. New advertising sections in `ReportTemplates`

Where: `backend/app/Domain/Reports/ReportTemplates.php`.

1. Add each new key to `SECTIONS` (the registry is built from it, so a section cannot be missing from `components()`). Proposed keys: `ads` (ad level), `forms` (form level), `ad_comparison` (period or entity against another). `content` and `comparison` already exist; extend their `metrics`, do not duplicate them.
2. Add a `COMPONENTS[<key>]` entry: `type` (`table` or `chart`), `metrics` (every figure it may carry), `money_metrics` (the subset that is money: spend, cpl, cpql, cac, roas, revenue, cost per anything).
3. If the section shows the company's own cost or other people's data, add it to `NOT_FOR_PARTNERS`. Add it to `NOT_BY_PLATFORM` only when it cannot be cut by platform.
4. Add it to `MONEY` when any of its figures is money, so the "cost and revenue off" switch reaches it.
5. Add it to the `management` template (it uses `SECTIONS`) and, where it belongs, to a named template's list.

Rules the build must keep (they are what `ReportRegistryServerSideTest` already asserts for the existing sections):

- Hiding is done where the payload is built, not in the SPA: a money metric the owner did not choose is absent from the JSON, and with the cost and revenue sections off no money figure appears in any other section.
- The same engine builds the internal and the external figure (no second calculation).

## 2. Tests to add (names are suggestions)

All with two workspaces (`provisionTenant('A')`, `provisionTenant('B')`), as `ReportRegistryServerSideTest` does.

- `AdSectionsMoneyHiddenTest`: a link for `ads`, `forms`, `ad_comparison` with money metrics not chosen has none of `spend`, `cpl`, `cpql`, `cac`, `roas`, `revenue` anywhere in the public JSON (`assertStringNotContainsString` on the encoded payload), and with them chosen they are there.
- `SharedReportNoPersonalDataTest`: seed a lead with a distinctive name, phone and email; for every section in `SECTIONS`, the public payload (`GET /api/v1/shared/reports/{token}`) and its exports (`/export`) contain none of them, by default. If a section ever needs a person's name it must be an explicit per-link switch that is off by default and recorded in the link's settings.
- `SharedAdAccountProjectIsolationTest`: one ad account connected to workspace A with campaigns in project P1 and P2; a link scoped to P1 carries only P1's campaigns, ads and forms; a link of workspace B (even with the same ad account id in its own integration) carries none of A's rows; a project uuid of workspace B in A's request answers 404.
- A snapshot link keeps its stored figures after the live data changes (the existing `frozen_payload` behaviour), and a section added later does not alter an older link's `sections`.

## 3. What not to change

Link tokens, `expires_at`, the password, `allow_download`, pause/revoke/archive, schedules and their email attachments, and the public route throttles stay as they are; old links keep working.

## 4. Done means

The three tests above pass on CI (PHP 8.4), the sections appear in the owner's settings screen with a name in both languages (the contract test), and a link opened on production shows the new section without money when money is off. Until then the item is `IMPLEMENTED_NOT_VERIFIED` at best.
