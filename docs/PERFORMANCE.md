# Performance

Measured against a single tenant holding **10,000 leads**, through the real
middleware and controller stack. Reproduce it in two commands:

```bash
php artisan leadflow:seed-load-test --leads=10000 --tenant=loadtest
php artisan leadflow:measure --tenant=loadtest
```

Requests are dispatched into the HTTP kernel rather than sent over the network,
so the numbers describe our code and not the dev server's single-threaded socket
handling. Each case runs twice; the second run is the one reported.

## Results

| Endpoint | Queries | Time | Payload |
| --- | ---: | ---: | ---: |
| Leads, page 1 | 5 | 14 ms | 19 KB |
| Leads, page 100 | 5 | 14 ms | 19 KB |
| Leads, search by name | 5 | 11 ms | 20 KB |
| Leads, search by phone | 5 | 12 ms | 1 KB |
| Leads, filters (status / combined / overdue) | 5 | 9 ms | 18–19 KB |
| Leads, malformed filter | 2 | 3 ms | — |
| Dashboard | 18 | 39 ms | 14 KB |
| Pipeline (6 columns) | 6 | 42 ms | 109 KB |
| Follow-ups, each bucket | 2 | 3 ms | — |
| Reports, each type | 2 | 8–9 ms | 1–5 KB |
| **Lead detail** (100 messages, 500 activities) | 8 | 10 ms | 19 KB |
| **Conversation**, first page | 4 | 6 ms | 26 KB |
| **Conversation**, last page | 4 | 4 ms | 9 KB |
| **Qualification breakdown** | 5 | 4 ms | 1 KB |
| **Campaign quality** | 2 | 11 ms | 5 KB |
| **Sales performance** | 2 | 8 ms | — |
| Users / Projects | 2 | 6–7 ms | 1–2 KB |

No endpoint exceeds 45 ms or 110 KB at this volume, and query counts are flat
with respect to the number of leads — the only counts that scale are with the
number of *columns* or *charts* on a screen, which are fixed.

## What was changed, and why

### Phone search stopped scanning text columns — 209 ms → 18 ms

A term made of digits was matched against `full_name`, `email` **and** `phone`
with leading-wildcard `ILIKE`, which no index can serve. Nobody searching a phone
number wants it matched against names, so a numeric term now goes straight to the
indexed `(tenant_id, phone_normalized)` lookup, with a `LIKE` on the raw column as
a fallback for a half-remembered number. Arabic-Indic digits are converted first,
so `٠٥١٢٣٤٥٦٧٨` takes the same path as `0512345678`.

### Name and email search became index-backed — 73 ms → 17 ms

Added GIN trigram indexes on `full_name` and `email`. `pg_trgm` needs privileges
some managed PostgreSQL plans withhold, so the migration degrades to the previous
behaviour and logs a warning rather than failing a deploy.

### The dashboard does fewer passes — 19 queries → 15

Four separate `COUNT`s over the same filtered set (hot, unassigned, new today,
appointments) became one aggregate `FILTER` pass, and the three follow-up bucket
counts became one. This is the most-requested endpoint in the product, and the
set it counts grows with the tenant.

### A busy lead costs the same as a new one

A lead that has been worked for six months carries hundreds of rows. The detail
screen caps the activity list and paginates the conversation, so opening it
costs the same eight queries whether the lead has two messages or two hundred —
and `per_page` is capped at 100, so it cannot be used to ask for the whole
history at once. `LeadDetailPerformanceTest` asserts the query count is
*identical* between a busy lead and a brand-new one, which is a stricter claim
than "fast enough" and does not drift as the machine changes.

### A partial index for the neglected-leads panel

```sql
CREATE INDEX leads_awaiting_first_contact_index
ON leads (tenant_id, created_at)
WHERE first_contact_at IS NULL AND status = 'new' AND deleted_at IS NULL
```

The panel only ever looks at new, untouched leads, which shrinks as a tenant
works its queue. Its count rides along with the dashboard's other tallies in the
same aggregate pass rather than taking a query of its own.

### A partial index for the overdue views

```sql
CREATE INDEX leads_open_follow_up_index ON leads (tenant_id, next_follow_up_at)
WHERE next_follow_up_at IS NOT NULL AND status NOT IN ('won','lost') AND deleted_at IS NULL
```

The overdue list only ever looks at open leads with a follow-up, which is a small
fraction of the table.

### The pipeline sends half the bytes — 208 KB → 104 KB

A column shows about six cards before it scrolls, so fetching fifty per column was
sending 200 KB to render a fraction of it. The default is now 25; each column
still reports its true total, so nothing is hidden.

The board had also been issuing a count plus a fetch plus two eager loads **per
column** — roughly 24 queries. It is now one windowed query plus one grouped
count, so adding a stage would not add queries.

## Guardrails that keep it this way

* `Model::preventLazyLoading()` outside production, so a missing eager load fails
  loudly in development instead of quietly costing hundreds of queries later.
* Server-side pagination everywhere, capped at 100 per page.
* `LeadQueryBuilder` allow-lists sortable columns; no user input reaches `DB::raw`.
* A test asserts the pipeline's query count does not grow with the number of
  stages, and another asserts a numeric search never touches the name columns.

## Reproducing

```bash
cd backend
php artisan leadflow:seed-load-test --leads=10000 --tenant=loadtest
```

The command refuses to run in production, and the tenant it fills must already
exist.

## Deliberately not done

PostgreSQL is comfortably sufficient at this scale and well beyond it. No search
engine, no read replica, no caching layer — each would add an operational burden
the numbers above do not justify. Revisit when a single tenant passes roughly
100k leads or the dashboard moves past ~200 ms.

## Latency, Nov 4, 2026

`php artisan leadflow:measure --tenant=e2e-alpha --runs=20`: 10,043 leads, a developer laptop, in-process. This is our code on this machine, not the production host or a network round trip.

| Endpoint | Queries | p50 | p95 | Payload |
| --- | --- | --- | --- | --- |
| Leads, page 1 | 13 | 40 ms | 43 ms | 31 KB |
| Leads, search by name | 13 | 40 ms | 42 ms | 35 KB |
| Work Now | 14 | 81 ms | 85 ms | 6 KB |
| Dashboard | 29 | 116 ms | 122 ms | 23 KB |
| Pipeline | 7 | 61 ms | 68 ms | 163 KB |

Measuring found one N+1: each lead read its project's settings on its own, 50 queries on Work Now. Work Now went from 64 queries to 14 and the lead list from 38 to 13. `ProjectSettingsQueriesTest` keeps it that way.


## Every request and every screen start, Dec 20, 2026

Reported on production: authenticated calls alone took 250–860 ms (`/api/health` about 150 ms), opening `/automation` fired
about 25 parallel calls, and the slowest took 2–4 s. The read below is of the code, with the numbers measured **locally**
(PHP 8.3, PostgreSQL 16, empty workspace, in-process, 25 calls a screen two seconds apart). They are not live numbers and no
live gain is claimed: what the change removes is work and lock waits, and only a production read after release shows what
that is worth on the small php-fpm pool.

What was found, and what changed:

| Cause | Where | Change |
| --- | --- | --- |
| One token UPDATE per call. Sanctum stamps `last_used_at` on every request, so a screen opening with two dozen calls queued two dozen writes on one row | Sanctum guard | `App\Models\PersonalAccessToken`: stamped at most once a minute, by a conditional UPDATE. Local: 25 writes in 25 calls, 0 after (calls inside the same minute) |
| Two queries before every request, health check included: does `platform_settings` exist, then read it | `PlatformSettings::apply()`, run on boot and on every job | Rows cached for a minute in their stored, encrypted form, dropped on every console write. 0 queries on a warm request |
| Lists of project names pulled the whole funnel board (about a dozen grouped passes over the leads), under five different query keys, so one screen could ask five times | `GET /projects`, pickers | `?lite=1` returns names only; one shared `['projects','list']` key. Local: 18 queries, now 5 |
| The workspace settings row read again and again (6 to 10 times a request) | `Thresholds::workspace()` | Reads the row the request already loaded |
| One integration lookup per provider and per source, 13 repeats | `IntegrationHealthReport` | One read of the workspace's integrations, one grouped read of last arrivals. Local: 42 queries, now 27 |
| The automation summary was cached under a key with the workspace and no scope, so a company-limited member and an admin of one workspace shared an entry | `AutomationCentreController::summary` | `TenantCache`: the key always carries the tenant and the company, project and partner narrowing; nothing is cached with no workspace bound |
| Three private channels authorised on every start | `useLiveFeed` | Two at start (own feed, workspace leads for managers); the development feed is joined only while the project's Development tab is open |
| `/auth/me` sent again by every caller at once; `/companies` asked again on every screen after a 403 | `stores/auth.ts`, `features/companies.ts` | One request shared by simultaneous callers; a refused list is remembered as empty for five minutes |
| `/integrations/health` could sit as a skeleton for the client's 30 s timeout times three tries | `IntegrationGrid` | 12 s per request, one retry, an error with retry, and "slow" after 15 s. The cards below share the same entry |

Local per call (median of 25): `/auth/me` 9 → 8 queries, `/projects` 18 → 11 (5 with `lite`), `/integrations/health` 42 → 27,
`/dashboard` 38 → 27, `/notifications` 7 → 6, `/follow-ups/counts` 8 → 7. In-process time moved 5.6 → 5.1 ms, 11.3 → 7.9 ms
(4.9 ms with `lite`), 15.2 → 10.2 ms and 24.1 → 16.4 ms. Two dashboard query-budget tests that failed on `develop` now
pass; no budget was raised.

Skeletons: `PendingBlock` (an error with a retry the moment a read fails, "slow" after 15 s) replaces the bare skeleton on the
automation routines, agents and simulation panels, the journey strip, ad connections, conversion health, notification
preferences, email delivery, self-approval and anomaly settings. About forty other panels still show `Skeleton` when there is
no data and have not been checked one by one.

Not measured: the live pool, the cold first request after a deploy, the cost of the realtime handshake, and the cached summary
(the 46 queries behind it are unchanged; only its sharing is now safe). `GET /companies` still answers 403 to a role the
workspace refused; the client now asks once instead of on every screen.

Proof that one workspace never reads another's cached answer: `RequestBootstrapCostTest::test_one_workspace_never_reads_another_workspaces_cached_answer`
and `::test_two_people_of_one_workspace_under_different_companies_do_not_share_an_entry`.
