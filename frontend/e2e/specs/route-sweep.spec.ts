import { expect, test, type Page } from '@playwright/test'
import { apiGet, apiLogin } from '../fixtures/api'
import { ALPHA, PASSWORD } from '../fixtures/data'
import { authenticateAs, authenticateAsPlatform } from '../fixtures/pages'
import { ensurePlatformOwner, resetFixtures } from '../fixtures/seed'

/**
 * The route sweep: the owner's console and every route a workspace person can open, at the three widths that matter
 * (320 the smallest phone, 390 the usual one, 1366 the commonest laptop), in Arabic right-to-left.
 *
 * Two promises per page, nothing about its look:
 *   1. the page does not scroll sideways (document width = window width, within a pixel);
 *   2. the page raises no console error and no uncaught exception while it loads.
 *
 * It runs in CI only (the browser suite is not run on feature pull requests and not required locally). A failing route
 * names itself in the test title, so the finding is the route, the width and the evidence, never "the sweep failed".
 * Routes with an id take the first one the fixtures hold. A route a role may not open lands on a redirect: that page is
 * then swept as whatever it redirected to, which is the thing a person would see.
 */
const OWNER = 'owner@e2e-sweep.test'
const WIDTHS = [320, 390, 1366] as const

/** Workspace routes with no parameter, from `App.tsx` (the dev design-system page and the public pages are not product screens). */
const WORKSPACE_ROUTES = [
  '/dashboard', '/my-day', '/work', '/data-quality', '/automation', '/leads', '/pipeline', '/campaigns', '/tracking', '/audit', '/partners',
  '/visits', '/agents', '/creatives', '/inbox', '/tasks', '/follow-ups', '/companies', '/projects', '/reports', '/emails', '/integrations',
  '/readiness', '/access', '/users', '/settings', '/settings/profile', '/notifications',
]
const OWNER_ROUTES = ['/platform']

/** Console messages that are the browser talking about the network rather than the page failing. */
const NOISE = [/favicon/i, /Failed to load resource: the server responded with a status of (401|403|404)/i, /net::ERR_(ABORTED|BLOCKED_BY_CLIENT)/i, /ResizeObserver loop/i,
  // The email preview is `sandbox=""` on purpose; Chrome says so when Playwright's own init script is kept out of it.
  /Blocked script execution in 'about:srcdoc'/i]

/** The same preview, seen as an exception: a script Playwright adds to every frame asks the sandboxed one for its service worker. The product never does. */
const SANDBOXED_FRAME = /Failed to read the 'serviceWorker' property from 'Navigator'.*sandboxed/i

function watch(page: Page): () => string[] {
  const seen: string[] = []
  // The browser's own "Failed to load resource" line carries no address; the response that failed does.
  let failedAt = ''
  page.on('response', (response) => { if (response.status() >= 400) failedAt = `${response.status()} ${response.request().method()} ${new URL(response.url()).pathname}` })
  page.on('pageerror', (error) => { if (!SANDBOXED_FRAME.test(error.message)) seen.push(`exception: ${error.message}`) })
  page.on('console', (message) => {
    if (message.type() === 'error' && !NOISE.some((pattern) => pattern.test(message.text()))) {
      seen.push(`console.error: ${message.text().slice(0, 200)}${/Failed to load resource/i.test(message.text()) && failedAt ? ` [${failedAt}]` : ''}`)
    }
  })

  return () => seen
}

async function overflow(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

async function sweep(page: Page, path: string, width: number) {
  const problems = watch(page)
  await page.setViewportSize({ width, height: width < 600 ? 800 : 768 })
  await page.goto(path)
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  await expect(page.locator('#root')).not.toBeEmpty()
  // Settled: the page-level fallbacks and skeletons are gone, then one frame for charts to size.
  await page.waitForLoadState('networkidle').catch(() => undefined)
  await page.waitForTimeout(400)

  expect(await overflow(page), `${path} at ${width}px scrolls sideways`).toBeLessThanOrEqual(1)
  // The errors go in the message itself: the summary keeps only its first lines, and "raised errors" alone names no cause.
  const raised = problems()
  expect(raised, `${path} at ${width}px raised errors: ${raised.join(' ; ').replace(/\s+/g, ' ').slice(0, 600)}`).toEqual([])
}

test.describe('Route sweep: workspace', () => {
  let leadId = ''
  let projectId = ''

  test.beforeAll(async () => {
    resetFixtures()
    const admin = await apiLogin(ALPHA.admin.email, PASSWORD)
    try {
      const leads = await apiGet<{ id: string }[] | { leads?: { id: string }[] }>(admin, '/api/v1/leads?per_page=1')
      leadId = (Array.isArray(leads) ? leads : (leads.leads ?? []))[0]?.id ?? ''
      const projects = await apiGet<{ id: string }[] | { projects: { id: string }[] }>(admin, '/api/v1/projects')
      projectId = (Array.isArray(projects) ? projects : projects.projects)[0]?.id ?? ''
    } finally {
      await admin.dispose()
    }
  })

  for (const width of WIDTHS) {
    test(`every workspace route at ${width}px has no sideways scroll and no console error`, async ({ page }) => {
      test.setTimeout(10 * 60_000)
      await authenticateAs(page, ALPHA.admin.email)

      const routes = [...WORKSPACE_ROUTES, ...(leadId ? [`/leads/${leadId}`] : []), ...(projectId ? [`/projects/${projectId}`] : [])]
      expect(routes.length).toBeGreaterThan(25)

      const failures: string[] = []
      for (const path of routes) {
        try {
          await sweep(page, path, width)
        } catch (error) {
          failures.push(`${path}: ${(error as Error).message.split('\n').filter((line) => line.trim() !== '').slice(0, 10).join(' | ')}`)
        }
      }

      expect(failures, `${failures.length} of ${routes.length} routes failed at ${width}px`).toEqual([])
    })
  }

  test('a person limited to a single role sees the same promises: the rep and finance at 390px', async ({ page }) => {
    test.setTimeout(5 * 60_000)
    const failures: string[] = []
    for (const who of [ALPHA.rep1.email, ALPHA.finance.email, ALPHA.manager.email]) {
      await authenticateAs(page, who)
      for (const path of ['/dashboard', '/my-day', '/leads', '/visits', '/reports', '/notifications']) {
        try {
          await sweep(page, path, 390)
        } catch (error) {
          failures.push(`${who} ${path}: ${(error as Error).message.split('\n').filter((line) => line.trim() !== '').slice(0, 10).join(' | ')}`)
        }
      }
    }

    expect(failures).toEqual([])
  })
})

test.describe('Route sweep: owner console', () => {
  test.beforeAll(() => {
    resetFixtures()
    ensurePlatformOwner(OWNER, PASSWORD)
  })

  for (const width of WIDTHS) {
    test(`the owner's console at ${width}px has no sideways scroll and no console error`, async ({ page }) => {
      await authenticateAsPlatform(page, OWNER)
      const failures: string[] = []
      for (const path of OWNER_ROUTES) {
        try {
          await sweep(page, path, width)
        } catch (error) {
          failures.push(`${path}: ${(error as Error).message.split('\n').filter((line) => line.trim() !== '').slice(0, 10).join(' | ')}`)
        }
      }

      expect(failures).toEqual([])
    })
  }
})
