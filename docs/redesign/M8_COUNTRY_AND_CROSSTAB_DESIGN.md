# M8: country dimension and two-dimension cross-tab (design, no migration in this change)

Status: design only. Nothing here is built. IMPLEMENTED_NOT_VERIFIED does not apply yet.

## Country
- Today `leads` has `city` and `nationality` (strings) and no country column. The Rawaq sheet's GCC view needs a country cut.
- Option A (no migration): derive country from the phone's international prefix on `phone_normalized` (+966, +971, +965, +974, +973, +968) in a SQL CASE, the same way `budget` is banded. Unknown prefix falls in "other"; no phone falls in "not set". Cost: no storage, always consistent with the phone; a number on a foreign SIM is not the person's residence.
- Option B (additive migration): nullable `leads.country` (ISO-2), filled at ingestion from the form's country answer, backfilled from the prefix. Cost: a migration, a backfill, an ingestion mapping.
- Either way the list filter is `country[]` in `LeadQueryBuilder`, so a breakdown row count equals the length of the list it opens, and tenant isolation is the existing global scope.

## Cross-tab (dimension x dimension)
- Endpoint: `GET /analytics/breakdown?dimension=A&by=B`, same permission (`analytics.view`), same `LeadQueryBuilder` base, `group by A, B`.
- Cap B to 8 values (rest as "other") so the grid fits one screen without scrolling; cells link to the list filtered by both values, so each cell count equals its list.
- Shared reports: counts only, no links, owner and ad dimensions refused, as for the single breakdown.
- Display: a small matrix in the breakdown panel, rows = A, columns = B, share of row as shading.

## Awaiting the owner
1. Country: Option A (prefix, no migration) or Option B (stored column)?
2. Is a prefix-derived country acceptable in reports given foreign SIMs?
3. Cross-tab: allowed in shared (external) reports, or internal only?
