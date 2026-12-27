# Geography columns on `leads` (capture and storage; analysis is M8's)

| Column | Meaning |
|---|---|
| `country` | ISO 3166 alpha-2, nullable. Stated by the form, the source or the customer; else a hint from the phone prefix. |
| `region` | free text, nullable, as stated. |
| `city` | already existed. |
| `geo_source` | `stated_form`, `stated_source`, `stated_customer`, `phone_prefix_inferred`. |
| `geo_precision` | the finest level held: `country`, `region`, `city`; null when no country. |

Rules: a statement is never replaced by a hint; a hint is replaced by a later statement; null means unknown, never zero.
Capture: `LeadCountry::resolve` in `LeadIngestionService` (form target `lead.country` / `lead.region`, or `country` in any source payload).
Backfill: `php artisan leadflow:backfill-geography [--tenant=slug] [--batch=500] [--apply]` (dry run by default; only leads with no country; hint only).
Index: `(tenant_id, country)`. Migration is additive and reversible (rollback tested).
Reports sent outside must be aggregate only with a small-group threshold; that belongs to the analysis side.
