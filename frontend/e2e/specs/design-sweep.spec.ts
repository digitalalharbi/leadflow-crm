import { expect, test, type Page } from '@playwright/test'
import { apiGet, apiLogin } from '../fixtures/api'
import { ALPHA, PASSWORD } from '../fixtures/data'
import { authenticateAs, authenticateAsPlatform } from '../fixtures/pages'
import { PARAM_ROUTES, PLATFORM_ROUTES, PUBLIC_ROUTES, WORKSPACE_ROUTES } from '../fixtures/routes'
import { ensurePlatformOwner, resetFixtures } from '../fixtures/seed'

/**
 * The design sweep: every route of the router, at 320, 390, 768 and 1440, in light and dark, right-to-left and
 * left-to-right. What it asks of each page is what the design system promises, not how it looks:
 *
 *   1. the page does not scroll sideways, and no visible box pokes out past the window;
 *   2. there is no native list (`<select>`) anywhere on the page;
 *   3. a name clipped with an ellipsis carries its full text on hover (`title`, `aria-label` or `data-full`);
 *   4. cards in one grid row are one height (`[data-equal-row]` children and `BoardGrid`), and a grid row leaves no blank track;
 *   5. no console error and no uncaught exception while it loads.
 *
 * Run it one combination at a time (the machine has two CPUs): SWEEP_THEME=dark SWEEP_LOCALE=en SWEEP_WIDTHS=390,1440 npx playwright test design-sweep --project=webkit
 * Defaults: light, Arabic, all four widths. The route list is `e2e/fixtures/routes.ts`, kept equal to the router by `src/routerInventory.test.ts`.
 */
const THEME = (process.env.SWEEP_THEME ?? 'light') as 'light' | 'dark'
const LOCALE = (process.env.SWEEP_LOCALE ?? 'ar') as 'ar' | 'en'
const WIDTHS = (process.env.SWEEP_WIDTHS ?? '320,390,768,1440').split(',').map(Number)
const DIR = LOCALE === 'ar' ? 'rtl' : 'ltr'

const NOISE = [/favicon/i, /Failed to load resource: the server responded with a status of (401|403|404)/i, /net::ERR_(ABORTED|BLOCKED_BY_CLIENT)/i, /ResizeObserver loop/i,
  // The email preview is `sandbox=""` on purpose; Chrome says so when Playwright's own init script is kept out of it.
  /Blocked script execution in 'about:srcdoc'/i]

/** The same preview, seen as an exception: a script the test tool adds to every frame asks the sandboxed one for its service worker. The product never does. */
const SANDBOXED_FRAME = /service ?worker is disabled because the context is sandboxed/i

function watch(page: Page): () => string[] {
  const seen: string[] = []
  page.on('pageerror', (error) => { if (!SANDBOXED_FRAME.test(error.message)) seen.push(`exception: ${error.message}`) })
  page.on('console', (message) => {
    if (message.type() === 'error' && !NOISE.some((pattern) => pattern.test(message.text()))) seen.push(`console.error: ${message.text().slice(0, 200)}`)
  })

  return () => seen
}

interface Findings { overflowPx: number; poking: string[]; selects: number; unlabelledEllipsis: string[]; unevenRows: string[] }

/** One pass in the page: everything the promises above need, measured where the page is drawn. */
async function measure(page: Page): Promise<Findings> {
  return page.evaluate(() => {
    const root = document.documentElement
    const vw = root.clientWidth
    const describe = (el: Element) => `${el.tagName.toLowerCase()}${el.getAttribute('data-testid') ? `[${el.getAttribute('data-testid')}]` : ''}.${String(el.className).split(' ').slice(0, 2).join('.')}`
    const visible = (el: Element) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' }
    // A box inside a deliberately scrolling or clipping ancestor is not a page problem.
    const clipped = (el: Element) => { for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) { const o = getComputedStyle(p); if (/(auto|scroll|hidden|clip)/.test(o.overflowX)) return true } return false }

    const poking: string[] = []
    const unlabelled: string[] = []
    for (const el of Array.from(document.body.querySelectorAll('*'))) {
      if (!visible(el)) continue
      const r = el.getBoundingClientRect()
      if (!clipped(el) && (r.right > vw + 1 || r.left < -1) && getComputedStyle(el).position !== 'fixed') poking.push(describe(el))
      const s = getComputedStyle(el)
      if (s.textOverflow === 'ellipsis' && el.scrollWidth > el.clientWidth + 1) {
        // Hovered as a person would: the app names a clipped text the moment the pointer reaches it.
        el.dispatchEvent(new PointerEvent('pointerover', { bubbles: true }))
        const named = el.hasAttribute('title') || el.hasAttribute('aria-label') || el.hasAttribute('data-full') || el.closest('[title],[aria-label],[data-full]')
        if (!named) unlabelled.push(`${describe(el)} "${(el.textContent ?? '').slice(0, 30)}"`)
      }
    }

    const uneven: string[] = []
    for (const grid of Array.from(document.querySelectorAll('[data-equal-row], [data-testid$="-grid"]'))) {
      const kids = Array.from(grid.children).filter(visible)
      const rows = new Map<number, number[]>()
      for (const kid of kids) { const r = kid.getBoundingClientRect(); const key = Math.round(r.top / 4); rows.set(key, [...(rows.get(key) ?? []), Math.round(r.height)]) }
      for (const heights of rows.values()) if (heights.length > 1 && Math.max(...heights) - Math.min(...heights) > 2) uneven.push(`${describe(grid)} ${heights.join('/')}`)
    }

    return { overflowPx: root.scrollWidth - vw, poking: poking.slice(0, 5), selects: document.querySelectorAll('select').length, unlabelledEllipsis: unlabelled.slice(0, 5), unevenRows: uneven.slice(0, 5) }
  })
}

async function sweep(page: Page, path: string, width: number) {
  const problems = watch(page)
  await page.setViewportSize({ width, height: width < 600 ? 800 : 900 })
  await page.goto(path)
  await expect(page.locator('html')).toHaveAttribute('dir', DIR)
  await expect(page.locator('#root')).not.toBeEmpty()
  await page.waitForLoadState('networkidle').catch(() => undefined)
  await page.waitForTimeout(400)
  const found = await measure(page)
  const where = `${path} @${width} ${THEME}/${LOCALE}`

  // Everything wrong with the page in one message, with the elements named: "clips a name" alone does not say which.
  const wrong: string[] = []
  if (found.overflowPx > 1) wrong.push(`scrolls sideways by ${found.overflowPx}px`)
  if (found.poking.length) wrong.push(`boxes outside the window: ${found.poking.join(', ')}`)
  if (found.selects) wrong.push(`${found.selects} native select`)
  if (found.unlabelledEllipsis.length) wrong.push(`clips with no full text on hover: ${found.unlabelledEllipsis.join(', ')}`)
  if (found.unevenRows.length) wrong.push(`cards of unequal height in one row: ${found.unevenRows.join(', ')}`)
  // Opened here without the request an assistant sends with it, and the server says so; a 422 anywhere else is a defect.
  const raised = problems().filter((message) => !(path === '/connect/authorize' && message.includes('status of 422')))
  if (raised.length) wrong.push(`errors: ${raised.join(' ; ').replace(/\s+/g, ' ').slice(0, 500)}`)
  if (wrong.length) throw new Error(`${where} ${wrong.join(' || ')}`)
}

async function prepare(page: Page) {
  await page.addInitScript(([theme, locale]) => {
    try { localStorage.setItem('leadflow.appearance', theme); localStorage.setItem('leadflow.locale', locale) } catch { /* private mode */ }
  }, [THEME, LOCALE])
}

test.describe(`Design sweep ${THEME}/${LOCALE}`, () => {
  const ids: Record<string, string> = {}

  test.beforeAll(async () => {
    resetFixtures()
    const admin = await apiLogin(ALPHA.admin.email, PASSWORD)
    const first = async (url: string, key: string) => {
      try {
        const body = await apiGet<unknown>(admin, url)
        const list = Array.isArray(body) ? body : ((Object.values(body as Record<string, unknown>).find(Array.isArray) as unknown[]) ?? [])
        ids[key] = (list[0] as { id?: string } | undefined)?.id ?? ''
      } catch { ids[key] = '' }
    }
    try {
      await first('/api/v1/leads?per_page=1', 'leads')
      await first('/api/v1/projects', 'projects')
      await first('/api/v1/campaigns', 'campaigns')
    } finally {
      await admin.dispose()
    }
  })

  for (const width of WIDTHS) {
    test(`public pages at ${width}px`, async ({ page }) => {
      test.setTimeout(10 * 60_000)
      await prepare(page)
      const failures: string[] = []
      for (const path of PUBLIC_ROUTES) {
        try { await sweep(page, path, width) } catch (error) { failures.push(`${path}: ${(error as Error).message.split('\n').slice(0, 3).join(' | ')}`) }
      }
      expect(failures, `${failures.length} of ${PUBLIC_ROUTES.length} public routes failed at ${width}px`).toEqual([])
    })

    test(`workspace routes at ${width}px`, async ({ page }) => {
      test.setTimeout(15 * 60_000)
      await prepare(page)
      await authenticateAs(page, ALPHA.admin.email)
      const routes = [...WORKSPACE_ROUTES, ...PARAM_ROUTES.flatMap((r) => (ids[r.resource] ? [r.build(ids[r.resource])] : []))]
      const failures: string[] = []
      for (const path of routes) {
        try { await sweep(page, path, width) } catch (error) { failures.push(`${path}: ${(error as Error).message.split('\n').slice(0, 3).join(' | ')}`) }
      }
      expect(failures, `${failures.length} of ${routes.length} routes failed at ${width}px`).toEqual([])
    })
  }
})

test.describe(`Design sweep, owner console ${THEME}/${LOCALE}`, () => {
  const OWNER = 'owner@e2e-sweep.test'

  test.beforeAll(() => {
    resetFixtures()
    ensurePlatformOwner(OWNER, PASSWORD)
  })

  for (const width of WIDTHS) {
    test(`platform console at ${width}px`, async ({ page }) => {
      test.setTimeout(10 * 60_000)
      await prepare(page)
      await authenticateAsPlatform(page, OWNER)
      const failures: string[] = []
      for (const path of PLATFORM_ROUTES) {
        try { await sweep(page, path, width) } catch (error) { failures.push(`${path}: ${(error as Error).message.split('\n').slice(0, 3).join(' | ')}`) }
      }
      expect(failures, `${failures.length} of ${PLATFORM_ROUTES.length} platform routes failed at ${width}px`).toEqual([])
    })
  }
})
