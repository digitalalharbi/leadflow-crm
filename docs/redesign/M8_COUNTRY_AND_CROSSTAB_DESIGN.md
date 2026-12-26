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

## Two proposals, ready for the owner (nothing built)

### Proposal A: country from the phone prefix (no migration)
- What: `LeadBreakdown::countrySql()` is a CASE over `leads.phone_normalized`: +966 SA, +971 AE, +965 KW, +974 QA, +973 BH, +968 OM, any other +prefix `other`, no phone `null` ("—").
- Dimension `country` and list filter `country[]` use that same expression, so a country's count is the length of its list. Works in the cross-tab (#951) as a new fixed column.
- Cost: one SQL expression and its test; reports change the day the owner says yes. Limit: it is where the SIM is registered, not where the buyer lives; a Saudi number held by a Kuwaiti buyer is counted as SA.
- Reversible: remove the expression; no data touched.

### Proposal B: stored country (additive migration, delegated as non-destructive)
- What: nullable `leads.country` (char 2, indexed with `tenant_id`), filled at ingestion from the form's country answer when there is one, else from the prefix (Proposal A's rule) and marked as derived in `leads.meta`; one-time backfill from the prefix for existing rows, in chunks, never overwriting a value a person set.
- Dimension `country` and filter `country[]` read the column. A person can correct it on the lead.
- Cost: migration, ingestion mapping, backfill job, edit control; the safest answer for GCC reports because corrections persist.
- Risk to name: the backfill touches every lead row; it runs in chunks off-peak and is repeatable.

### What the owner chooses
1. A (fast, approximate) or B (stored, correctable). A can be shipped first and replaced by B later without changing the report or the filter name.
2. For either: may a shared (external) report show countries as counts, with no list links? Default if no answer: internal only.
