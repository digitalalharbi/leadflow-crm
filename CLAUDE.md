# مهتم (Leads CRM) — session bootstrap

**`origin/main` and `origin/develop` on `https://github.com/digitalalharbi/leadflow-crm` are the
single source of truth.** Not a local branch, not a worktree, not anything said in an earlier
conversation. Where memory and Git disagree, Git is right and memory is stale.

`مهتم` is a multi-tenant, white-label CRM for teams that buy leads and have to call them back fast.
Laravel 12 API + React 19 SPA, PostgreSQL 16, Redis 7, Horizon. Arabic RTL by default, English LTR
supported. The full description is [`README.md`](README.md) — this file does not repeat it.

## Start of every session

```bash
git fetch origin
git log --oneline -10 origin/develop
git status
```

Then read, in this order — they are the project's own record and they outrank any recollection:

- @docs/PROJECT_STATE.md — the recovery checkpoint: last verified commit, open pull requests, the
  commands that verify, the standing blockers, the safe next action
- @docs/GITHUB_FLOW.md — how a change reaches `develop`, then `main`, then a server
- @docs/REQUIREMENTS_MATRIX.md — every requirement and its state
- @docs/MULTI_TENANCY.md — the isolation model, which is the one thing in this product that must
  never regress
- @docs/TESTING.md — what runs, and what each suite is responsible for
- @docs/SECURITY.md and @docs/POST_LAUNCH_SECURITY.md
- @README.md — the product, the stack, local setup, the integrations

`NEXT_SESSION.md`, `BUILD_STATUS.md`, `GAP_MATRIX.md` and `DESIGN_PROGRESS.md` are earlier narrative
snapshots. Read them for intent, never for current state — several are months old. If a document
contradicts the code, the code is the fact and the document is a defect worth fixing.

## How work reaches main

```
feat/* → PR → CI → merge to develop → staging (when configured) → develop → PR → main → production
```

- **`develop` is the integration branch.** Branch from it, open the pull request into it.
- **`main` is releases only.** It is never touched by development.
- Branch names: `feat/<scope>`, `fix/<scope>`, `chore/<scope>`.
- CI (`ci.yml`) runs on every pull request and on every push to `develop` and `main`: Backend
  (Pint, `composer validate`, migrations, PHPUnit on PostgreSQL, tenant isolation), Frontend
  (ESLint, strict TypeScript, Vitest, production build) and End-to-end (Playwright against the real
  API and SPA). **Green means the code is sound** — nothing about a server, a secret or a domain can
  make it red.
- `deploy-staging.yml` and `deploy-production.yml` run no tests and report `NOT CONFIGURED` rather
  than failing when their host variables are absent. A deploy that did not happen is never reported
  as one.

## Working alongside another session

- **One session, one branch, one worktree.** `~/Developer/leadflow-crm` is the primary clone and a
  concurrent session may be working in it; `git worktree add ../<name> -b <branch> origin/develop`
  rather than sharing a tree.
- Stage **only the files you changed, by explicit path** — never `git add .`, `-A`, or a whole
  directory. Before every commit: `git status --short` and `git diff --cached --name-only`.
- Never reset, restore, stash, checkout over or reformat another session's files. Format only what
  you changed.
- Never force-push, never delete a branch, never rewrite remote history.

## Execution policy (owner decision, 11 December 2026)

The owner approved continuing ordinary, in-scope work without asking again for each feature:

- **Keep going.** Do not stop after a commit, a pull request or a merge; stop for a real blocker, a risk to production,
  or a mandatory approval.
- **Batch low-risk work.** Compatible, low-risk changes go in one branch and one pull request. Changes to tenant
  isolation, migrations, security and permissions stay in their own pull request when safety calls for it.
- **Use CI instead of repeating it.** Do not re-run passing checks without a reason; while CI runs, do other independent
  work. Do not merge before the required checks pass on the real change.
- **Fewer merges and releases.** `feat/*` or `fix/*` → PR → CI → `develop` → staging when configured → release PR →
  `main`. `main` is never a development branch; no force-push, no direct push to `main`, no admin bypass.
- **Do not rebuild what exists.** Read the code before adding anything; an existing fix on another branch is coordinated
  and merged, not redone.
- **No Anthropic-API automation in GitHub Actions.** Repository autopilots that call the Anthropic API are not used.
  This is about developing the repository, not about the AI agents inside the product.
- **Standing delegation (owner, 11 December 2026, evening).** The owner delegates ordinary development end to end,
  permanently: build, test, merge, deploy and verify on production through Claude in Chrome and `gh`, without waiting
  for a reply. Stop-and-ask instructions are lifted for ordinary development actions. **Auto-merge is enabled** on the
  repository by the owner and may be used for pull requests whose required checks have passed on the exact head; a
  release PR to `main` is merged only when Backend, Frontend and End-to-end are green on that head, and the deploy is
  verified on production afterwards. External blockers and mandatory approvals are recorded and worked around, never
  bypassed.
- **The standing controls still hold:** tenant isolation, tests, privacy, secrets, permissions, mandatory approvals,
  and the status vocabulary below (never "deployed" or `LIVE_VERIFIED` without evidence). Do not change repository
  visibility, permissions or protection settings without the owner.
- Documentation changes travel with the code that needs them.

## The upgrade program (owner decision, 12 December 2026)

Bring Mohtam to CampaignsHub's maturity — function, design and engineering, not restyling. The items, what each one is
today and what is next are in `docs/UPGRADE_PROGRAM.md`; read it before starting program work and update it with the
change that moves an item. CampaignsHub (`~/Developer/CampaignsHub`, read-only) is the reference.

- **Keep everything that works:** features, data, reports, shared links, email, permissions and integrations.
- **No empty pages, no controls that do nothing, no second service for what exists, no new paid service.**
- **Arabic is Saudi white dialect**, short headings and labels, little text, few steps and dropdowns.
- **Phone first:** iOS and Android, Chrome, Safari, Firefox and Edge.
- **What an AI client can do is what its person can do, checked on the server,** and whatever sends to a customer,
  spends money, changes access or deletes waits for that person's approval in Mohtam.
- **An item is done only when it works, is tested and is verified on production.** Otherwise it says how far it got,
  in the status vocabulary below.

The design constitution, the data-integrity rules (`LeadCounters` as the single source of every lead number, the card
count equal to the list it opens) and the parallel-development rules are written in full in [`AGENTS.md`](AGENTS.md).

## The gate

```bash
cd backend  && ./vendor/bin/pint --test && php artisan test
cd frontend && npm run lint && npm run typecheck && npm run test && npm run build
cd frontend && npm run test:e2e
```

Backend tests run against **PostgreSQL**, not SQLite: the app uses `jsonb`, `ilike` and aggregate
`FILTER`, none of which SQLite supports.

## The rules that are not negotiable

- **Tenant isolation is the product.** `tenant_id` on every customer table, a global scope plus
  policies, and a tenant cannot read another tenant's row even with a valid UUID. Every change that
  touches a query, a route or a policy says in its pull request which test proves one tenant cannot
  see another's data.
- **No secret value in any file, commit, log or document.** `docs/SECRETS_INVENTORY.md` is the
  inventory; values live on the server.
- **Nothing is hard-coded in the SPA that a tenant brands** — company name, product name, logo,
  favicon, colours and support details are read from the API at runtime.
- **A Saudi phone number written five ways is one lead.** Duplicate detection normalises
  `0512345678`, `512345678`, `966512345678`, `+966 51 234 5678` and `٠٥١٢٣٤٥٦٧٨` to one key. Never
  weaken it; a second row for a returning caller is a double-counted lead and an invented
  conversion rate.
- **Lost always requires a reason.** A pipeline that can lose a lead silently cannot report why.
- Do not fabricate business data. Demo and sandbox data is labelled as such.

## The owner's global policy

`~/.claude/CLAUDE.md` carries the owner's operating policy for every project. **This file outranks
it on anything it addresses** — it fills gaps, it never overrides a decision made here.

## Status vocabulary

`VERIFIED` built and proven here, evidence named · `IMPLEMENTED_NOT_VERIFIED` written, not proven —
not done · `AWAITING_CREDENTIALS` complete, needs a credential · `BLOCKED_EXTERNAL` waiting on the
owner or a provider · `LIVE_VERIFIED` real credentials, a real round trip, and the result visible in
the product. Never write `LIVE_VERIFIED`, or "deployed", without that external evidence.
