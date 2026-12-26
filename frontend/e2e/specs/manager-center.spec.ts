import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/** The manager's side of the one home board — and nobody else's. */
test.describe('Manager view of the home board', () => {
  test.beforeAll(() => resetFixtures())

  test('the board shows the response gauge and the revenue tile without a second strip', async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/dashboard')

    const board = page.getByTestId('dashboard-board')
    await expect(board.getByTestId('sla-ring')).toBeVisible()
    await expect(board.getByTestId('sla-breached')).toHaveText(/\d/)
    await expect(board.getByTestId('kpi-revenue-value')).toHaveText(/\S/)
    await expect(page.getByTestId('manager-kpis')).toHaveCount(0)
  })

  test('the team view shows the funnel, team, temperature and what automation did', async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/dashboard')
    await page.getByTestId('home-view-team').click()

    const center = page.getByTestId('manager-center')
    await expect(center).toBeVisible()
    for (const card of ['manager-funnel', 'manager-team', 'manager-temperature', 'manager-automation']) {
      await expect(center.getByTestId(card), card).toBeVisible()
    }

    const automation = center.getByTestId('manager-automation')
    for (const ring of ['coverage', 'human', 'lost']) {
      await expect(automation.getByTestId(`ring-${ring}`), `${ring} ring`).toBeVisible()
      // A percentage, or a dash when there is nothing to divide — never blank.
      await expect(automation.getByTestId(`ring-${ring}-value`), `${ring} value`).toHaveText(/^(\d[\d.,٠-٩]*%|—)$/)
    }
    await expect(automation.getByTestId('automation-qualify-value')).toHaveText(/\S/)
    await expect(automation.getByTestId('automation-recovered-value')).toHaveText(/\d/)
    await expect(automation.getByTestId('automation-trend')).toBeVisible()

    // The money by lead quality is a donut, or says plainly that nothing was won.
    const revenue = page.getByTestId('manager-revenue-quality')
    await expect(revenue).toBeVisible()
    await expect(revenue.locator('svg').or(revenue.getByTestId('revenue-quality-empty')).first()).toBeVisible()
  })

  test('the manager figures follow the page period', async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/dashboard')

    const asked = page.waitForResponse((r) => r.url().includes('/dashboard/manager') && r.url().includes('days=7'))
    await page.getByTestId('range-filter-last7').click()
    const body = await (await asked).json()

    expect(body.data.automation.trend).toHaveLength(7)
  })

  test('a tile opens the list it counts', async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/dashboard')
    await page.getByTestId('attention-stalled-action').or(page.getByTestId('now-hot-go')).first().click()
    await expect(page).toHaveURL(/\/(leads|follow-ups)/)
  })

  test('a sales rep does not see it, and does not ask for it', async ({ page }) => {
    const asked: string[] = []
    page.on('request', (request) => { if (request.url().includes('/dashboard/manager')) asked.push(request.url()) })

    await signInAs(page, ALPHA.rep1.email)
    await page.goto('/dashboard?tab=performance')
    await expect(page.getByTestId('analytics-board')).toBeVisible()
    await expect(page.getByTestId('home-view-team')).toHaveCount(0)
    expect(asked).toEqual([])
  })
})
