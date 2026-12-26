import { expect, test, type Page } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { apiLogin, apiPost } from '../fixtures/api'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * A role that holds `automation.view` and nothing else, against the real API.
 *
 * The Vitest sweep covers it with empty answers; this one gives it real ones. The server lets `automation.view` read the
 * message templates, the delivery summary and the communications centre, and preview a template (RoutePermission::alsoGrantedBy),
 * but not the email log or the delivery lead lists, which stay `leads.view`. The person must open /emails and /automation
 * and press every tab without one refused request.
 */
const EMAIL = 'automation-only@e2e.test'
const ROUTES = ['/automation', '/emails', '/communications', '/settings', '/agents', '/dashboard', '/leads', '/inbox']
const TABS = '[role="tab"], [data-testid^="tab-"], [data-testid$="-tab"], [data-testid^="area-tab"]'

async function pressTabs(page: Page) {
  const count = await page.locator(TABS).count()
  for (let i = 0; i < Math.min(count, 14); i += 1) {
    const tab = page.locator(TABS).nth(i)
    if (!(await tab.isVisible().catch(() => false))) continue
    await tab.click({ timeout: 3000 }).catch(() => undefined)
    await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => undefined)
    await page.waitForTimeout(200)
  }
}

test.describe('automation.view and nothing else', () => {
  test.beforeAll(() => {
    if (!process.env.E2E_SKIP_RESET) resetFixtures()
  })

  test('opens what it may, is refused what it may not, and never asks for a thing it cannot read', async ({ page }) => {
    test.setTimeout(240_000)

    const admin = await apiLogin(ALPHA.admin.email)
    const made = await apiPost(admin, '/api/v1/access/roles', { name: 'Automation reader', base_role: 'sales', grants: { automation: ['view'] } })
    expect(made.status()).toBe(201)
    const roleId = (await made.json()).data.role.id
    const created = await apiPost(admin, '/api/v1/users', { name: 'Reader', email: EMAIL, password: 'Password123!', access_role_id: roleId })
    expect(created.status()).toBe(201)
    await admin.dispose()

    const person = await apiLogin(EMAIL)
    const me = (await (await person.context.get('/api/v1/auth/me')).json()).data
    expect(me.permissions).toContain('automation.view')
    expect(me.permissions).not.toContain('leads.view')

    // What the server lets it read, and what it keeps closed.
    for (const open of ['/api/v1/message-templates', '/api/v1/messaging/delivery']) expect((await person.context.get(open)).status(), open).toBe(200)
    expect((await apiPost(person, '/api/v1/message-templates/preview', { subject: 'a', body: 'b' })).status()).not.toBe(403)
    for (const shut of ['/api/v1/email-messages', '/api/v1/messaging/delivery/leads?days=7&channel=email&group=failed', '/api/v1/leads']) {
      expect((await person.context.get(shut)).status(), shut).toBe(403)
    }
    await person.dispose()

    // The screens: no 403 and no 5xx on any of them, any tab.
    await authenticateAs(page, EMAIL)
    const refused = new Set<string>()
    page.on('response', (response) => {
      const status = response.status()
      if (!response.url().includes('/api/') || !(status === 403 || status >= 500)) return
      refused.add(`${new URL(page.url()).pathname} <- ${status} ${response.request().method()} ${new URL(response.url()).pathname}`)
    })

    for (const route of ROUTES) {
      await page.goto(route)
      await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => undefined)
      await page.waitForTimeout(300)
      await pressTabs(page)
    }

    await page.goto('/emails')
    await expect(page.getByTestId('route-blocked')).toHaveCount(0)
    await page.goto('/leads')
    await expect(page.getByTestId('route-blocked')).toHaveAttribute('data-from', '/leads')

    expect([...refused], 'requests this role was refused').toEqual([])
  })
})
