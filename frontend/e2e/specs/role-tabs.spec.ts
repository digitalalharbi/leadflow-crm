import { expect, test, type Page } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * Every role, every screen, every tab — against the real API and real answers.
 *
 * The role sweep in Vitest (`src/test/roleSweep.test.tsx`) opens each screen with empty answers, so a page that
 * only asks for more once it has data is never seen asking. This is the same promise with the data in: each
 * fixture role opens each screen it is allowed, then presses every tab on it, and no response may be a 403
 * (the screen asked for what the role cannot read) or a 5xx. Other 4xx are listed in the report.
 */
const ROLES = [ALPHA.admin, ALPHA.manager, ALPHA.rep1, ALPHA.marketing, ALPHA.salesManager, ALPHA.finance, ALPHA.projectManager, ALPHA.client, ALPHA.broker]

const ROUTES = [
  '/dashboard', '/my-day', '/work', '/data-quality', '/automation', '/leads', '/pipeline', '/campaigns', '/tracking', '/audit', '/partners',
  '/visits', '/agents', '/creatives', '/inbox', '/tasks', '/follow-ups', '/companies', '/projects', '/reports', '/emails', '/integrations',
  '/access', '/users', '/settings', '/notifications',
  ...['general', 'branding', 'leads', 'scoring', 'qualify', 'alerts', 'approvals', 'delivery', 'privacy', 'subscription'].map((s) => `/settings?s=${s}`),
]

const TABS = '[role="tab"], [data-testid^="tab-"], [data-testid$="-tab"], [data-testid^="area-tab"]'

async function pressTabs(page: Page) {
  const count = await page.locator(TABS).count()

  for (let i = 0; i < Math.min(count, 14); i += 1) {
    const tab = page.locator(TABS).nth(i)
    if (!(await tab.isVisible().catch(() => false))) continue
    await tab.click({ timeout: 3000 }).catch(() => undefined)
    await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => undefined)
    await page.waitForTimeout(250)
  }
}

test.describe('Role sweep with answers', () => {
  test.beforeAll(() => {
    if (!process.env.E2E_SKIP_RESET) resetFixtures()
  })

  for (const role of ROLES) {
    test(`${role.email} meets no refused request on any screen or tab`, async ({ page }) => {
      test.setTimeout(420_000)
      await authenticateAs(page, role.email)

      const refused = new Set<string>()
      const other = new Set<string>()
      page.on('response', (response) => {
        const status = response.status()
        if (status < 400 || !response.url().includes('/api/')) return
        const line = `${status} ${response.request().method()} ${new URL(response.url()).pathname}`
        if (status === 403 || status >= 500) refused.add(`${new URL(page.url()).pathname}${new URL(page.url()).search} <- ${line}`)
        else other.add(`${new URL(page.url()).pathname} <- ${line}`)
      })

      for (const route of ROUTES) {
        await page.goto(route)
        await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => undefined)
        await page.waitForTimeout(300)
        await pressTabs(page)
      }

      if (other.size) test.info().annotations.push({ type: 'other 4xx', description: [...other].join('\n') })
      expect([...refused], `${role.email}: a screen or tab asked for what the role cannot read`).toEqual([])
    })
  }
})
