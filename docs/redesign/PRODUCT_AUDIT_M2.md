# M2 product audit — platform owner, workspaces, people, data

Status vocabulary: REAL = reaches the server and the database and is covered by a test I read or ran; PARTIAL = real but with a named gap; MISSING = no route or table found. "Read" means I read the code; nothing here was tried on production, and Nasel/Rawaq were not touched.

| Function | State | Evidence | Gap / next | Priority |
|---|---|---|---|---|
| Create a company (owner) | REAL | `TenantController::store` -> `TenantProvisioningService`; `PlatformOwnerJourneyTest` | Did not say what the company does; every company got units and reservations | done here (`activity`) |
| Property assumptions (units, reservations, property type) | PARTIAL | Modules exist (`WorkspaceModules`), off by owner switch only; `Lead` and the lead form assumed property fields | A general business now starts without units/reservations and without the property-type field. Older companies keep everything. Qualification fields (purpose, bedrooms, area, financing) still show whenever they hold a value; not gated | High (next: gate the qualification card and the project units tab on the same flag) |
| Plans, subscription lifecycle | REAL | `PlanController`, `SubscriptionController` (activate, extend, past due, suspend, reactivate, cancel), journey test | Plan price absent shows "—" (correct); no proration | Low |
| Usage and quotas | REAL | `PlatformUsageController`, quota sheet | Storage meter is whatever the server reports; not re-measured here | Low |
| Platform board (companies, reasons, priority) | REAL | `OrganizationBoardController`, count = list tests | Reasons only for recent events (7 days) | Done in #700/#710/#743 |
| Failed jobs per company | REAL (in #743) | Tagged at dispatch, nullable `tenant_id`, retry per company | Old rows stay unattributed; migration is additive and ships in #743 (the "deferred" one) | Merge #743 |
| Service readiness / health | REAL | `ServiceCentre` reads three existing sources | No live provider round trip tried | Medium |
| Roles and custom permissions | REAL | `AccessController`, `AccessResolver`, `DynamicAccessTest` | `alsoGrantedBy` vs controller guard disagreed for sales-based custom roles | Fixed in its own PR (#766) |
| Users: deactivate | PARTIAL -> REAL | Open leads stayed on the inactive rep (the Team board only counted them) | `release_leads` returns open leads to the unassigned pool, audited; UI asks when the rep has leads | done here |
| Audit trail | REAL | Company audit + platform audit, both with detail | Company audit filters by server-side summary only | Low |
| Data quality / repairs | REAL | `DataQualityController`, repairs preview/apply/undo | Not re-read in this audit | Medium |
| Duplicates and safe merge | REAL | `DuplicateFinder`, `LeadMerger`, merge preview route | Not re-tested here | Medium |
| Import / export | REAL | `imports`, `exports` routes and tests exist | Not re-read | Medium |
| Onboarding of a new workspace | PARTIAL | Checklist and a test lead (`onboarding/*`) | No guided first-run by activity (what to set up for a clinic vs a property company) | High |
| Team goals / targets | MISSING | No route, table or screen for targets or teams | Needs a design: target per person/team/period, progress from `LeadCounters` | High |
| Settings per workspace | REAL | `Settings.tsx` forms (kept as cards: they are forms) | none | - |

## Not covered by this audit
M1, M3-M10 lanes; reports; inbox; automation; the real Redis behaviour of queue retries; anything on production.
