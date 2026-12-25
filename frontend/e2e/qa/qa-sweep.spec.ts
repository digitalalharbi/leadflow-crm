import { expect, test, type Page } from '@playwright/test'
import { mkdirSync, appendFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { apiGet, apiLogin } from '../fixtures/api'
import { ALPHA, BETA, PASSWORD } from '../fixtures/data'
import { authenticateAs, authenticateAsPlatform } from '../fixtures/pages'
import { ensurePlatformOwner, resetFixtures } from '../fixtures/seed'
import { measure, type Finding } from './measure'
import { applyState, type QaState } from './states'
// @ts-expect-error the inventory is plain ESM shared with the node guards
import { inventory } from '../../scripts/lib/routerInventory.mjs'

/**
 * The M10 visual and functional sweep. It reads the route list from the router (never from a hand-kept list), signs in as
 * each role, and for every route and every tab on it measures what a person would notice: sideways scroll, things outside the
 * window, native lists, raw keys, uncut names, unreachable touch targets, uneven cards, holes, console errors.
 *
 *   QA_FULL=1                 all eight widths (320 360 390 430 768 1024 1366 1440), light+dark, ar+en
 *   QA_WIDTHS=390,1440        explicit widths     QA_THEMES=light,dark     QA_LOCALES=ar,en
 *   QA_ROLES=admin,rep1       roles (admin manager rep1 finance marketing client broker owner anonymous isolation)
 *   QA_STATES=normal,loading,error,empty,stress
 *   QA_ROUTES=/reports,/leads only routes containing one of these
 *   QA_STRICT=1               soft findings (layout holes, unequal heights, 24-32px targets) fail too
 *   QA_SHOTS=dir QA_SHOT_PREFIX=after   writes dir/<prefix>-<route>-<width>.jpg of every page (before/after evidence)
 *
 * Run serialized on the shared machine:  flock /tmp/heavy.lock npx playwright test -c playwright.qa.config.ts
 * The report (every finding, hard and soft) is appended to e2e/.qa-report/<project>.jsonl and summarised by `npm run qa:report`.
 */
const ALL_WIDTHS = [320, 360, 390, 430, 768, 1024, 1366, 1440]
const list = (name: string, fallback: string[]) => (process.env[name] ? process.env[name]!.split(',').map((s) => s.trim()).filter(Boolean) : fallback)
const WIDTHS = (process.env.QA_FULL ? ALL_WIDTHS.map(String) : list('QA_WIDTHS', ['390', '1440'])).map(Number)
const THEMES = list('QA_THEMES', process.env.QA_FULL ? ['light', 'dark'] : ['light'])
const LOCALES = list('QA_LOCALES', process.env.QA_FULL ? ['ar', 'en'] : ['ar'])
const ROLES = list('QA_ROLES', ['admin'])
const STATES = list('QA_STATES', ['normal']) as QaState[]
const FILTER = list('QA_ROUTES', [])
const STRICT = Boolean(process.env.QA_STRICT)
const SHOTS = process.env.QA_SHOTS
const PREFIX = process.env.QA_SHOT_PREFIX ?? 'qa'
const OWNER = 'owner@e2e-qa.test'

const USERS: Record<string, string> = {
  admin: ALPHA.admin.email, manager: ALPHA.manager.email, rep1: ALPHA.rep1.email, finance: ALPHA.finance.email,
  marketing: ALPHA.marketing.email, client: ALPHA.client.email, broker: ALPHA.broker.email,
}

type Route = { path: string; group: 'public' | 'workspace' | 'platform'; redirectTo: string | null; components: string[]; tabs: { name: string; keys: string[] }[] }
const ROUTES = (inventory().rows as Route[]).filter((r) => r.path !== '/dev/design-system' && !(r.redirectTo && r.components.length === 0))

const NOISE = [/favicon/i, /Failed to load resource/i, /net::ERR_(ABORTED|BLOCKED_BY_CLIENT|FAILED)/i, /ResizeObserver loop/i]

function report(project: string, row: Record<string, unknown>) {
  const file = join('e2e', '.qa-report', `${project}.jsonl`)
  mkdirSync(dirname(file), { recursive: true })
  appendFileSync(file, JSON.stringify(row) + '\n')
}

async function prepare(page: Page, theme: string, locale: string) {
  await page.addInitScript(([t, l]) => {
    try { localStorage.setItem('leadflow.appearance', t); localStorage.setItem('leadflow.locale', l) } catch { /* private mode */ }
  }, [theme, locale])
}

/** Opens one route and returns what was wrong with it, tabs included. */
async function inspect(page: Page, ctx: { project: string; role: string; path: string; width: number; theme: string; locale: string; state: QaState }): Promise<string[]> {
  const problems: string[] = []
  const runtime: string[] = []
  const onError = (e: Error) => runtime.push(`exception: ${e.message.slice(0, 160)}`)
  const onConsole = (m: { type: () => string; text: () => string }) => { if (m.type() === 'error' && !NOISE.some((p) => p.test(m.text()))) runtime.push(`console.error: ${m.text().slice(0, 160)}`) }
  page.on('pageerror', onError)
  page.on('console', onConsole)
  try {
    await page.setViewportSize({ width: ctx.width, height: ctx.width < 600 ? 800 : 800 })
    await page.goto(ctx.path, { timeout: 45_000 })
    await expect(page.locator('html')).toHaveAttribute('dir', ctx.locale === 'ar' ? 'rtl' : 'ltr')
    await expect(page.locator('#root')).not.toBeEmpty()
    if (ctx.state === 'loading') await page.waitForTimeout(1_500)
    else {
      await page.waitForLoadState('networkidle').catch(() => undefined)
      await page.waitForTimeout(500)
    }
    const landed = new URL(page.url()).pathname
    const tag = `${ctx.role} ${ctx.path}${landed !== ctx.path ? ` -> ${landed}` : ''} @${ctx.width} ${ctx.theme}/${ctx.locale}/${ctx.state}`
    const record = (view: string, findings: Finding[]) => {
      for (const f of findings) {
        report(ctx.project, { ...ctx, landed, view, ...f })
        if (f.hard || STRICT) problems.push(`${tag}${view ? ` [${view}]` : ''} ${f.kind}: ${f.detail}`)
      }
    }
    record('', await measure(page))

    if (ctx.state === 'error') {
      const body = (await page.locator('body').innerText()).slice(0, 4000)
      if (/SQLSTATE|internal secret detail|Stack trace/i.test(body)) problems.push(`${tag} leaks a raw server error to the person`)
      if (body.trim().length < 20) problems.push(`${tag} is blank when the server fails; it must say what failed and offer a retry`)
    }

    // Every tab on the page, opened, then measured: a sub-view is a page.
    const tabs = page.locator('[role=tab]:visible')
    const count = Math.min(await tabs.count(), 16)
    for (let i = 0; i < count; i++) {
      const tab = tabs.nth(i)
      const name = ((await tab.getAttribute('data-testid')) ?? (await tab.innerText()).trim()).slice(0, 30)
      try {
        await tab.click({ timeout: 4_000 })
        await page.waitForLoadState('networkidle').catch(() => undefined)
        await page.waitForTimeout(350)
        record(`tab:${name}`, await measure(page))
      } catch {
        problems.push(`${tag} tab "${name}" could not be opened`)
      }
    }
    if (SHOTS) {
      mkdirSync(SHOTS, { recursive: true })
      const slug = ctx.path.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'home'
      await page.screenshot({ path: join(SHOTS, `${PREFIX}-${slug}-${ctx.width}.jpg`), type: 'jpeg', quality: 55, fullPage: false })
    }
    if (runtime.length && ctx.state !== 'error') problems.push(`${tag} raised ${runtime.slice(0, 3).join(' | ')}`)
  } catch (error) {
    problems.push(`${ctx.role} ${ctx.path} @${ctx.width}: ${(error as Error).message.split('\n')[0]}`)
  } finally {
    page.off('pageerror', onError)
    page.off('console', onConsole)
  }
  return problems
}

let ids: Record<string, string> = {}

test.beforeAll(async () => {
  resetFixtures()
  ensurePlatformOwner(OWNER, PASSWORD)
  const admin = await apiLogin(ALPHA.admin.email, PASSWORD)
  const first = async (url: string, pick: (b: any) => { id?: string }[] | undefined) => {
    try { return pick(await apiGet<any>(admin, url))?.[0]?.id ?? '' } catch { return '' }
  }
  try {
    ids = {
      '/leads/:id': await first('/api/v1/leads?per_page=1', (b) => (Array.isArray(b) ? b : b.leads)),
      '/projects/:id': await first('/api/v1/projects', (b) => (Array.isArray(b) ? b : b.projects)),
      '/campaigns/:id': await first('/api/v1/campaigns', (b) => (Array.isArray(b) ? b : b.campaigns)),
      '/tracking/forms/:id': await first('/api/v1/tracking/forms', (b) => b.forms),
    }
  } finally {
    await admin.dispose()
  }
  // The owner's company page needs a company id: the first one the owner's own list holds.
  const owner = await apiLogin(OWNER, PASSWORD, '/api/v1/platform/auth/login')
  try {
    const body = await apiGet<any>(owner, '/api/v1/super-admin/tenants')
    const list = Array.isArray(body) ? body : (body.tenants ?? body.data ?? [])
    ids['/platform/companies/:id'] = list[0]?.id ?? list[0]?.uuid ?? ''
  } catch {
    ids['/platform/companies/:id'] = ''
  } finally {
    await owner.dispose()
  }
})

const swept = (r: Route, role: string) => {
  if (FILTER.length && !FILTER.some((f) => r.path.includes(f))) return false
  if (role === 'anonymous') return r.group === 'public'
  if (role === 'owner') return r.group === 'platform'
  return r.group === 'workspace'
}

for (const role of ROLES) for (const state of STATES) for (const theme of THEMES) for (const locale of LOCALES) for (const width of WIDTHS) {
  test(`${role} · ${state} · ${theme} · ${locale} · ${width}px: every route`, async ({ page: first }, info) => {
    let page = first
    test.setTimeout(25 * 60_000)
    const setup = async (p: Page) => {
      await prepare(p, theme, locale)
      if (role === 'owner') await authenticateAsPlatform(p, OWNER)
      else if (role === 'isolation') await authenticateAs(p, BETA.admin.email)
      else if (role !== 'anonymous') await authenticateAs(p, USERS[role])
      await applyState(p, state)
    }
    await setup(page)
    const context = page.context()
    /** A crashed tab (the dev server and five other agents share two CPUs) is replaced, not allowed to fail every route after it. */
    const run = async (args: Parameters<typeof inspect>[1]) => {
      let result = await inspect(page, args)
      if (result.some((r) => /Page crashed|Target (page|closed)|Timeout \d+ms exceeded/.test(r)) && !result.some((r) => /raised|overflow|clipped/.test(r))) {
        try { await page.close() } catch { /* already gone */ }
        try {
          page = await context.newPage()
          await setup(page)
          result = await inspect(page, args)
        } catch (error) {
          result.push(`${args.role} ${args.path} @${args.width}: the browser could not give a fresh page (${(error as Error).message.split('\n')[0]})`)
        }
      }
      return result
    }

    const failures: string[] = []
    const skipped: string[] = []
    if (role === 'isolation') {
      // Tenant isolation in the browser: beta's admin opens alpha's lead, project and campaign by id. Nothing of alpha's may appear.
      const alpha = ids['/leads/:id']
      for (const path of [`/leads/${alpha}`, `/projects/${ids['/projects/:id']}`, `/campaigns/${ids['/campaigns/:id']}`]) {
        if (path.endsWith('/')) continue
        await page.goto(path)
        await page.waitForLoadState('networkidle').catch(() => undefined)
        const text = await page.locator('body').innerText()
        for (const secret of ALPHA.projects) if (text.includes(secret)) failures.push(`beta admin sees alpha's "${secret}" at ${path}`)
        if (text.includes(ALPHA.companyName)) failures.push(`beta admin sees alpha's company name at ${path}`)
      }
      expect(failures).toEqual([])
      return
    }
    for (const route of ROUTES.filter((r) => swept(r, role))) {
      let path = route.path
      const sectionKeys = route.tabs.flatMap((t) => t.keys)
      if (path.includes(':section')) {
        // A section address (`/platform/:section`) is swept once per section the page declares.
        for (const key of sectionKeys.filter((k) => !['companies'].includes(k))) failures.push(...(await run({ project: info.project.name, role, path: path.replace(':section', key), width, theme, locale, state })))
        continue
      }
      if (path.includes(':')) {
        const id = ids[path]
        if (!id) { skipped.push(`${path} (no fixture id)`); continue }
        path = path.replace(':id', id)
        if (path.includes(':')) { skipped.push(path); continue }
      }
      if (/:/.test(path)) { skipped.push(`${path} (needs a token the fixtures cannot hold)`); continue }
      failures.push(...(await run({ project: info.project.name, role, path, width, theme, locale, state })))
    }
    if (skipped.length) info.annotations.push({ type: 'not-swept', description: skipped.join(', ') })
    expect(failures, `${failures.length} finding(s)`).toEqual([])
  })
}
