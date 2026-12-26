import { expect, test } from '@playwright/test'
import { apiLogin } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/** The operations home, the history of who changed what, and the box that finds and does. */
test.describe('Operations home, history and the command palette', () => {
  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  test('the home answers what is waiting, shows four lights, and each answer is a link to what it counts', async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
    // The nine answers come from one endpoint; the home draws the ones with something waiting as cards.
    const pulse = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/v1/dashboard/ops' && r.ok())
    await page.goto('/dashboard')
    const answers = (await (await pulse).json()).data.answers as Record<string, number>
    expect(Object.keys(answers)).toEqual(expect.arrayContaining(['leads_today', 'interested', 'hot', 'needs_human', 'visits_today', 'reservations_pending', 'won_today', 'sla_late']))

    await expect(page.getByTestId('dashboard-board')).toBeVisible()
    await expect(page.getByTestId('attention-total')).toBeVisible()
    for (const key of ['automation', 'tracking', 'campaigns', 'backlog']) {
      await expect(page.getByTestId(`health-${key}`)).toBeVisible()
    }

    // The ones that wait on a person — handed over, visits, reservations — show as a card when they are above zero, and not before.
    for (const [key, to] of [['needs_human', /\/leads\?view=needs_human/], ['visits_today', /\/visits/], ['reservations_pending', /\/visits/]] as const) {
      const card = page.getByTestId(`ops-${key}`)

      if (answers[key] > 0) {
        await expect(card).toBeVisible()
        await expect(card).toHaveAttribute('href', to)
      } else {
        await expect(card).toHaveCount(0)
      }
    }

    // Who automation handed over and nobody has picked up opens exactly that list.
    if (answers.needs_human > 0) {
      await page.getByTestId('ops-needs_human').click()
      await expect(page).toHaveURL(/\/leads\?view=needs_human/)
    }
  })

  test('a rep sees their own board and no health lights', async ({ page }) => {
    await authenticateAs(page, ALPHA.rep1.email)
    await page.goto('/dashboard')
    await expect(page.getByTestId('dashboard-board')).toBeVisible()
    await expect(page.getByTestId('attention-total')).toBeVisible()
    await expect(page.getByTestId('ops-health')).toHaveCount(0)
  })

  test('history lists who did what, from what to what, and whether a person or the machine did it', async ({ page }) => {
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      // Something a person does.
      const partner = await admin.context.post('/api/v1/partners', { data: { name: 'وسيط السجل', type: 'broker' } })
      expect(partner.ok()).toBeTruthy()
      // And a change of another kind, so there is something to narrow to.
      const person = await admin.context.post('/api/v1/users', { data: { name: 'موظف السجل', email: 'audit-person@e2e.test', password: 'Password123!', role: 'sales' } })
      expect(person.status()).toBe(201)
    } finally {
      await admin.dispose()
    }

    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/audit')

    await expect(page.getByTestId('audit-list')).toBeVisible()
    const row = page.getByTestId('audit-partner.created').first()
    await expect(row).toBeVisible()
    const meta = row.locator('[data-category]')
    await expect(meta).toHaveAttribute('data-category', 'campaigns')
    await expect(meta).toHaveAttribute('data-source', 'user')

    // Filters narrow it. Only a kind of change that happened has a card, so another one is taken from what is there.
    const other = page.locator('[data-testid^="audit-cat-"]:not([data-testid="audit-cat-all"]):not([data-testid="audit-cat-campaigns"])').first()
    await other.click()
    await expect(other).toHaveAttribute('aria-pressed', 'true')
    await expect(page.getByTestId('audit-partner.created')).toHaveCount(0)
  })

  test('only managers have a history', async ({ page }) => {
    await authenticateAs(page, ALPHA.rep1.email)
    await page.goto('/audit')
    await expect(page.getByTestId('route-blocked')).toHaveAttribute('data-from', '/audit')
  })

  test('the palette finds units, campaigns and partners — and offers what to do, only what the role may', async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/dashboard')
    await page.getByTestId('open-command-palette').click()

    // Nothing typed: the things to do.
    const results = page.getByTestId('command-palette-results')
    await expect(results).toBeVisible()
    for (const action of ['إنشاء عميل', 'حجز زيارة', 'إنشاء تقرير', 'فتح الأتمتة', 'فتح مشروع']) {
      await expect(results).toContainText(action)
    }

    await results.getByText('إنشاء عميل').click()
    await expect(page).toHaveURL(/\/leads\?new=1/)
    await expect(page.getByRole('dialog')).toBeVisible()
  })

  test('typing finds a partner and opens the page that lists them', async ({ page }) => {
    const admin = await apiLogin(ALPHA.admin.email)
    try {
      await admin.context.post('/api/v1/partners', { data: { name: 'وسيط البحث السريع', type: 'broker' } })
    } finally {
      await admin.dispose()
    }

    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/dashboard')
    await page.getByTestId('open-command-palette').click()
    await page.getByTestId('command-palette-input').fill('البحث السريع')
    const results = page.getByTestId('command-palette-results')
    await expect(results).toContainText('وسيط البحث السريع')
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/\/partners/)
  })

  test('a rep is not offered reports or automation in the palette', async ({ page }) => {
    await authenticateAs(page, ALPHA.rep1.email)
    await page.goto('/dashboard')
    await page.getByTestId('open-command-palette').click()
    const results = page.getByTestId('command-palette-results')
    await expect(results).toContainText('إنشاء عميل')
    await expect(results).not.toContainText('إنشاء تقرير')
    await expect(results).not.toContainText('فتح الأتمتة')
  })
})
