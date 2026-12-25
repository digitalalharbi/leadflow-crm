# مهتم — design system (reference implementation)

The visual authority is the supplied reference dashboard: soft grey frame on a
darker canvas, white rounded cards, a floating capsule header with a pill
navigation track, a compact icon rail with a green circular active state, deep
green accents, hatched rounded bars, pill filters. One system, applied through
tokens — no component carries a raw colour.

## Phase A — audit (what existed)

* Stack: React 19, Vite, Tailwind 4 (`@theme` tokens in `src/index.css`), no UI
  framework. Shared primitives already in `components/ui` (Card, Button, Badge,
  Tabs, Table, Drawer, Modal, Input/Select, PageHeader, States).
* Already token-driven and pill-based, so the reference was reached by changing
  tokens and the shell rather than rewriting screens.
* Navigation was a full-width labelled sidebar + a plain top bar.
* Constraints found in tests (kept, not weakened): KPI links and `kpi-*` hooks,
  `lead-flow` chart contract (3 named series, table view, print marks),
  1366×768 density budgets, one banner landmark, drawer on phones.

## Phase B — foundation (done)

| Area | Where |
|---|---|
| Colour, radius, shadow, spacing tokens | `src/index.css` `@theme` |
| Typography (Inter Variable + IBM Plex Sans Arabic, JetBrains Mono for technical values) | `:root --font-*`, `src/main.tsx` (self-hosted `@fontsource`) |
| App frame (outer canvas → rounded workspace) | `layout/AppShell.tsx` |
| Floating header + pill nav + account menu | `layout/Topbar.tsx` |
| Icon rail with tooltips | `layout/IconRail.tsx` |
| One navigation model for header, rail and phone drawer | `layout/navigation.ts` |
| Page title row above the rail (portal slot) | `ui/PageHeader.tsx` |
| Component classes (`chrome-circle`, `nav-pill`, `rail-item`, `segment`, `filter-pill`) | `src/index.css` |

### Palette (sampled from the reference; tenants may override `--brand`)

`--color-outer #dcdce0` · `--color-canvas #eeeeee` · surface `#ffffff` ·
`--brand #078759` · `--brand-secondary #139b70` · tint = 42 % brand on white ·
deep = 82 % brand on black · ink `#111111` · muted `#777777` · hairline `#f0f0f0`.
Tints are *derived* from `--brand`, so a white-label colour yields a coherent set.

### Typography

Body 400, labels 500, section/card titles 600, page title and key numbers 700.
Tabular numerals on tables, `time`, metrics and `.tabular`. Arabic gets looser
leading (1.75 body, 1.45 headings) and zero letter-spacing. Mono is applied to
`code`/`kbd`/`pre` and to technical inputs (hosts, SIDs, tokens, ids).

## Phase C — dashboard (done)

Reference grid (`hero | chart | total` / `mini | chart | pipeline` /
`table | table | pipeline`) over real data: needs-attention hero, hatched
rounded-bar lead flow, total + trend, conversion + funnel steps, team avatars,
recommended-leads table.

## Phase D — remaining screens (not done)

They inherit tokens, shell, typography and shared primitives automatically.
Per-screen composition against the reference is still to be reviewed:
Leads detail, Pipeline, Follow-ups, Projects, Project workspace, Companies,
Automation, Integrations, Reports, Data quality, Users, Settings, Readiness,
Login, drawers and modals.

## Known gaps

* Pixel comparison is by eye: the reference image is not stored in the repo, so
  no numeric screenshot diff has been run.
* On a short laptop (≤ 820 px high) the frame tightens (margins, header, rail
  items) to keep the working screens inside 1366×768.

## Visual primitives (`frontend/src/components/visual`)

The vocabulary every screen draws with: `Donut`, `RingProgress`, `ProgressBar`,
`PipelineFunnel`, `RankBars`, `KpiCard`/`Delta`, `ActionCard`, `StatusPill`.
Rules: colour comes from `tones.ts` (token-driven, white-label safe, brand ramps via
`color-mix`); state is shown by a badge (icon + colour + one word from the nine-word
status vocabulary) and never explained in a sentence; geometry is computed by pure
functions (`arcs`, `funnelRows`, `rank`, `clampPercent`) that are unit-tested. Technical
terms (API, OAuth, webhook, payload, queue, cursor, internal IDs) live only under
Advanced / Diagnostics / Settings. Arabic UI face is Noto Sans Arabic Variable
(IBM Plex Sans Arabic is a documented fallback and is not shipped); numbers are tabular.

## The three boards (`frontend/src/components/boards`)

The owner's standard from CampaignsHub, built once and used everywhere. A screen that shows one of these
questions uses the board; it does not draw its own.

| Board | Component | What it answers |
|---|---|---|
| 1. Conversion funnel | `FunnelBoard` (`DashboardFunnel` over the dashboard payload) | Overall rate, the biggest leak (largest share lost between two steps), volume and step rate per stage, cost per stage when the viewer may see cost, source marks |
| 2. Ring + ranked list | `RankedRingBoard` | One component: metric chips switch what the ring and the list measure, header sorts, search narrows, hover lights the arc, inline bars, platform colours; a row with no value stays as "—" and is not in the ring |
| 3. Period vs previous | `TrendsBoard` + `ChangePill` | Now and before on one scale, stock-style pill (green up, red down, grey flat, dash when there is nothing to compare; `invert` for cost and response time) |

Shared rules, enforced in `boardMath.ts` and its tests: a change is worked from the raw values and rounded only
for display; a missing figure is `null` and shows "—", never 0 and never a decline; long names are clipped with an
ellipsis and the full name in `title`, never widening a column; no select lists — filters are `FilterChips` and
required choices are `OptionChips`; notes are `Hint` (icon + tooltip), not lines of text. Colours are tokens
(`--brand`, `--chart-*`, platform colours from `palette.ts`), so white-label and dark mode follow.

Where they are used: dashboard and reports overview (funnel), reports KPI cards (change pill + trend), the live,
shared and snapshot report (`ReportSections`: funnel, platforms, campaigns, sources, comparison), and the report
settings preview.

## Shared component library (radical round, 2026-12-25)

One place to import from — `@/components/ui` (and `@/components/boards` for the three boards). A page does not draw its own card, chip row, empty state or dialog.

| Need | Component | Rule it carries |
|---|---|---|
| A state with a reason and a decision | `BoardCard` in a `BoardGrid` | Head (clipped name + figure) → drawn "what happened" box → arrow (turns in RTL) → "required" box in the state's tone → action at the foot. `h-full`; the grid is `auto-fit` + `auto-rows-fr`, so rows fill the width and cards in a row are one height. A missing base draws no bar |
| Ranked ring + list, funnel, period vs previous | `RankedRingBoard`, `FunnelBoard`, `TrendsBoard` + `ChangePill` | See the boards section |
| Platform filter | `PlatformChips` (import from `@/components/ui/PlatformChips`, not the barrel: the phone lead screen must not reach the charts) | One chip per platform with its colour mark from the chart palette, never the tenant brand; choosing it again clears |
| Any other filter / required choice | `FilterChips`, `OptionChips` | No native select anywhere (`noNativeSelect.test.ts`) |
| A small figure | `MetricPill` | Absent value is "—", never 0 |
| A state without a word | `StatusMark` (dot or icon disc), `StatusPill` (the nine-word vocabulary) | The word is the tooltip and the accessible name |
| An empty list | `EmptyState` with `next` | The one step that fills it: a link or a button, never "no data" alone |
| A note | `Hint` | Icon + tooltip, not a line of text |
| A change that needs input | `Sheet` | Named steps (next / back / done) so each step fits the screen; rises from the bottom on a phone |
| Loading | `Skeleton`, `PendingBlock` | Never blank, never an endless spinner |

### Guards (they fail the build, not a review)

* `ui/noNativeSelect.test.ts` — no `<select>` written anywhere.
* `ui/designSystem.test.tsx` — BoardCard clips a long name with the full one in `title`, shows no bar and no zero without a base; BoardGrid stretches and equalises rows; MetricPill shows "—"; PlatformChips are chips; Sheet steps.
* `routerInventory.test.ts` — every `<Route path>` in `App.tsx` is either in the sweep's route list (`e2e/fixtures/routes.ts`) or excluded there by name with a reason.
* `e2e/specs/design-sweep.spec.ts` — every route at 320 / 390 / 768 / 1440, light and dark, Arabic RTL and English LTR (`SWEEP_THEME`, `SWEEP_LOCALE`, `SWEEP_WIDTHS`), in Chromium and WebKit (`--project=webkit`): no sideways scroll, no box outside the window, no native select, no ellipsis without the full text on hover, equal-height cards in one row, no console error. Run one combination at a time; it is CI-only for the full matrix.

## The shells (radical round)

Two frames, chosen once in `AppShell` by who is signed in; they share no layout, only the bell and the account menu (`layout/HeaderControls.tsx`).

* **Workspace shell** — a short header (brand, company and project context, search, the one primary action "add lead", bell, account), the rail on a laptop (expanded from 1280 px, with section headings), the tab bar and More sheet on a phone. The header no longer repeats the destinations: one place names each one. Integrations sit under the sources section (where leads come from), not in the administration tail.
* **Owner console** — `PlatformShell`: its own dark bar with the console badge and its destinations as pills (they wrap under the brand on a phone), no rail, no company/project switchers, no lead search or add-lead, no tenant tab bar, no live lead feed.
* **Menu = route.** `navigationParity.test.ts` reads `navigation.ts` and `App.tsx`: a menu item may not name a permission its route does not accept (found and fixed: `/follow-ups` asked for `leads.execute` while the route accepts `leads.view`, so a role with only execute saw a link the route turned away).
* **Public chrome.** `pages/public/publicChrome.test.ts`: every public page is drawn by `PublicLayout` (one header and footer), every sign-in screen by `AuthShell`.
