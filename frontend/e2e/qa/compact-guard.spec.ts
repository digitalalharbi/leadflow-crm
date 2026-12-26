import { expect, test, type Page } from '@playwright/test'
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'
import { judge, ratchet, type Baseline, type CompactMetrics } from '../../src/test/compactRatchet'
import { measureCompact } from './compact'
// @ts-expect-error the inventory is plain ESM shared with the node guards
import { inventory } from '../../scripts/lib/routerInventory.mjs'

/**
 * The compact-design guard (M10). It measures, per route, the things scrollHeight/innerHeight cannot say: screens of height,
 * big blocks, cards in cards, nested scroll areas, wasted area, unreachable controls, clipped content, content outside the window,
 * and load time. It does NOT fail a page that has not been rebuilt: that page answers to its own allowance in
 * docs/redesign/compact-baseline.json, which may only go down (`COMPACT_UPDATE=1` lowers entries, never raises one).
 * A route listed in docs/redesign/compact-rebuilt.json answers to fixed budgets instead.
 *
 *   COMPACT_SIZES=1440x900,390x800   COMPACT_LOCALES=ar,en   COMPACT_THEMES=light,dark   COMPACT_ZOOM=200   COMPACT_ROUTES=/dashboard
 *   COMPACT_FULL=1   all eight sizes, both locales, both themes, 200% zoom
 *   COMPACT_UPDATE=1 write the lowered baseline        COMPACT_OUT=dir   write the run's numbers as JSON (before/after evidence)
 *
 * flock /tmp/heavy.lock npx playwright test -c playwright.qa.config.ts compact-guard
 */
const SIZES_ALL = ['320x700', '390x800', '768x1024', '1084x737', '1280x800', '1440x900', '1920x1080']
const list = (n: string, d: string[]) => (process.env[n] ? process.env[n]!.split(',').map((s) => s.trim()).filter(Boolean) : d)
const FULL = Boolean(process.env.COMPACT_FULL)
const SIZES = FULL ? SIZES_ALL : list('COMPACT_SIZES', ['390x800', '1440x900'])
const LOCALES = FULL ? ['ar', 'en'] : list('COMPACT_LOCALES', ['ar'])
const THEMES = FULL ? ['light', 'dark'] : list('COMPACT_THEMES', ['light'])
const ZOOMS = FULL ? [100, 200] : list('COMPACT_ZOOM', ['100']).map(Number)
const FILTER = list('COMPACT_ROUTES', [])

const docs = join(process.cwd(), '..', 'docs/redesign')
const baselineFile = join(docs, 'compact-baseline.json')
const rebuiltFile = join(docs, 'compact-rebuilt.json')
const readJson = <T>(f: string, d: T): T => (existsSync(f) ? (JSON.parse(readFileSync(f, 'utf8')) as T) : d)

type Route = { path: string; group: string; redirectTo: string | null; components: string[] }
const ROUTES = (inventory().rows as Route[]).filter((r) => r.group === 'workspace' && !r.path.includes(':') && !(r.redirectTo && r.components.length === 0) && r.path !== '/dev/design-system')

/** Primary tasks and the least number of presses each should need. Counted, not guessed: the test performs the presses. */
const TASKS: { name: string; from: string; steps: string[]; max: number }[] = [
  { name: 'open a lead from the list', from: '/leads', steps: ['a[href^="/leads/"]'], max: 1 },
  { name: 'open a project from the list', from: '/projects', steps: ['a[href^="/projects/"]'], max: 1 },
]

test.beforeAll(() => resetFixtures())

for (const size of SIZES) for (const locale of LOCALES) for (const theme of THEMES) for (const zoom of ZOOMS) {
  const [w, h] = size.split('x').map(Number)
  const label = `${size}${zoom === 100 ? '' : `@${zoom}%`} ${locale}/${theme}`
  test(`compact: ${label}`, async ({ page: first }, info) => {
    let page = first
    test.setTimeout(20 * 60_000)
    // Browser zoom of z% shows the page in a window z times narrower: that is what the page's own CSS sees.
    const setup = async (p: Page) => {
      // Browser zoom of z% shows the page in a window z times narrower: that is what the page's own CSS sees.
      await p.setViewportSize({ width: Math.round(w / (zoom / 100)), height: Math.round(h / (zoom / 100)) })
      await p.addInitScript(([t, l]) => { try { localStorage.setItem('leadflow.appearance', t); localStorage.setItem('leadflow.locale', l) } catch { /* private mode */ } }, [theme, locale])
      await authenticateAs(p, ALPHA.admin.email)
    }
    await setup(page)

    const baseline = readJson<Baseline>(baselineFile, {})
    const rebuilt = new Set(readJson<string[]>(rebuiltFile, []))
    const measured: Record<string, CompactMetrics> = {}
    const failures: string[] = []
    const regressions: string[] = []
    const improved: string[] = []
    for (const route of ROUTES.filter((r) => !FILTER.length || FILTER.some((f) => r.path.includes(f)))) {
      const once = async () => {
        const started = Date.now()
        await page.goto(route.path, { timeout: 45_000 })
        await page.waitForLoadState('networkidle', { timeout: 30_000 }).catch(() => undefined)
        const loadMs = Date.now() - started
        await page.waitForTimeout(600)
        return { ...(await measureCompact(page)), loadMs } as CompactMetrics
      }
      try {
        let now: CompactMetrics
        try {
          now = await once()
        } catch (error) {
          // A tab that crashed under memory pressure is replaced once; a second failure is a finding.
          if (!/crash|closed|Target/i.test((error as Error).message)) throw error
          try { await page.close() } catch { /* already gone */ }
          page = await first.context().newPage()
          await setup(page)
          now = await once()
        }
        const key = `${route.path}@${label}`
        measured[key] = now
        const verdict = judge(key, now, baseline, rebuilt.has(route.path), w)
        regressions.push(...verdict.failures.map((f) => `${key}: ${f}`))
        improved.push(...verdict.improved.map((m) => `${key}: ${m} improved`))
      } catch (error) {
        failures.push(`${route.path}@${label}: could not be measured (${(error as Error).message.split('\n')[0]})`)
      }
    }

    // Clicks to finish the primary tasks, once per run at the desktop size.
    if (w >= 1280 && zoom === 100 && locale === 'ar' && theme === 'light') {
      for (const task of TASKS) {
        let presses = 0
        try {
          await page.goto(task.from, { timeout: 30_000 })
          await page.waitForLoadState('networkidle', { timeout: 20_000 }).catch(() => undefined)
          for (const step of task.steps) { await page.locator(step).first().click({ timeout: 6_000 }); presses++ }
        } catch { presses = Infinity }
        info.annotations.push({ type: 'task', description: `${task.name}: ${presses} press(es), budget ${task.max}` })
        if (presses > task.max) failures.push(`task "${task.name}" needs ${presses} presses, budget ${task.max}`)
      }
    }

    if (process.env.COMPACT_OUT) {
      const out = join(process.env.COMPACT_OUT, `compact-${label.replace(/[^a-z0-9]+/gi, '_')}.json`)
      mkdirSync(dirname(out), { recursive: true })
      writeFileSync(out, JSON.stringify(measured, null, 1) + '\n')
    }
    if (process.env.COMPACT_UPDATE) writeFileSync(baselineFile, JSON.stringify(ratchet(baseline, measured), null, 1) + '\n')
    if (improved.length) info.annotations.push({ type: 'improved', description: `${improved.length} measure(s) below their allowance: run with COMPACT_UPDATE=1 to lower it` })
    // Writing the baseline records a new low and never judges: only a plain run fails on a regression.
    const judged = process.env.COMPACT_UPDATE ? failures : [...failures, ...regressions]
    expect(judged, `${judged.length} compact finding(s)`).toEqual([])
  })
}
