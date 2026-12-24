# Migration #547 — the unique-index swap on `leads`

File: `backend/database/migrations/2026_12_25_112000_create_contacts_and_opportunities.php`.
Proof: `backend/tests/Feature/Migration547SafetyTest.php` (isolated test database only; the swap test runs inside a transaction that is rolled back, the lock probe uses a scratch table it drops). No production data was touched, no production number is claimed here.

Status: `IMPLEMENTED_NOT_VERIFIED` on production. It is `VERIFIED` only as far as a local PostgreSQL 16 test database with 50,000 rows goes.

## What the migration does to `leads`

1. creates `contacts` and adds nullable `leads.contact_id` (+ index) — cheap, additive;
2. `create unique index leads_tenant_project_phone_unique on leads (tenant_id, coalesce(project_id, 0), phone_normalized)`;
3. `alter table leads drop constraint leads_tenant_phone_unique`.

The new index is built BEFORE the old constraint is dropped, so there is never a moment without uniqueness. Every existing row satisfies the new index because the old one was stricter (one number per workspace implies one number per project).

## Measured (50,000 leads, 2 workspaces, 3 projects + rows with no project, 1 in 50 rows with no number, 1 in 25 soft-deleted; local PG 16, laptop-class)

| Step | Time | Lock it takes | Effect on other sessions |
|---|---|---|---|
| bulk load of the 50k rows (33 indexes on `leads` already exist) | 6–11 s | — | test setup only |
| `create unique index ... (tenant_id, coalesce(project_id,0), phone_normalized)` | 0.12–0.23 s | `SHARE` | readers continue; INSERT/UPDATE/DELETE wait (proven with a second connection and `lock_timeout`) |
| `alter table leads drop constraint leads_tenant_phone_unique` | 1–2 ms | `ACCESS EXCLUSIVE` | everything waits, for milliseconds; nothing is rewritten |

Extrapolation, stated as such: the build is a sort of the three key columns, roughly linear in rows. Production's row count was not read by this lane; at ten times this volume expect seconds, not minutes, with writers paused that long. That is why the project's own notes call for a quiet window (`docs/LEAD_TO_REVENUE_PROGRESS.md`, item 10); it is not a long outage, and it needs no `CONCURRENTLY` (which cannot run inside the migration transaction anyway).

Planner check: the lookup shaped like the index (`tenant_id = ? and coalesce(project_id,0) = ? and phone_normalized = ?`) is an Index Scan on `leads_tenant_project_phone_unique`, not a sequential scan. Any query that filters on `phone_normalized` with a bare `project_id = ?` (without the `coalesce`) cannot use that index's second column; the duplicate finder must keep the coalesce shape.

## What the new index allows and still refuses (all asserted)

- allows: the same person in a second project; the same number in another workspace; many rows with no number;
- refuses: the same person twice in one project; the same person twice with no project (project 0); a soft-deleted lead still holds its number.

## Defect found and fixed with this lane

`down()` guarded the rollback with `DB::table('leads')->...->groupBy(...)->havingRaw(...)->exists()`. On PostgreSQL the builder's `exists()` wraps that as `select * ... group by`, which fails with SQLSTATE 42803 — so rolling back raised a SQL error on a clean table and never reached its own "person has opportunities in several projects" message. The guard is now a raw `select 1 ... limit 1`; the test proves it throws `Cannot restore the one-lead-per-phone index...` when a person has two opportunities, and that the new index is still there afterwards. `up()` is unchanged, so nothing about a database that already ran the migration changes.

## Rollback reality

`down()` can only succeed while no person has opportunities in two projects. After the first cross-project opportunity exists, the supported rollback is "deploy the previous code" with the new index left in place (it is compatible with the old code, which only ever creates one lead per phone). Taking the pre-deploy backup (the deploy already does) is the other half.

## Not proven here

Production row count and wall-clock time; behaviour under real concurrent write load (only the lock modes and a blocked writer were shown); replication or pooler effects.
