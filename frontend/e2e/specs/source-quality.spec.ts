import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs, openReportTab } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/** Where leads come from, ranked by how far they get. */
test.describe('Source quality', () => {
  test.beforeAll(() => resetFixtures())

  test('sources are ranked, each with the shape of its funnel', async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/reports')
    await openReportTab(page, 'quality')
    const report = page.getByTestId('quality-report')

    await page.getByTestId('quality-level').getByRole('tab', { name: 'المصدر' }).click()
    // The funnel of all sources, from the first stage to the last: the shape of how far leads get.
    const funnel = report.getByTestId('quality-funnel')
    await expect(funnel).toBeVisible()
    for (const stage of ['leads', 'qualified', 'won']) {
      await expect(funnel.getByTestId(`funnel-stage-${stage}`)).toBeVisible()
    }

    // Sources ranked on the board, best first on the metric it opens with (the value sort is the default).
    const rows = report.getByTestId('quality-board').locator('[data-testid^="ranked-row-"]')
    await expect(rows.first()).toBeVisible()
    const values = (await rows.locator('span.tabular-nums.font-bold').allInnerTexts()).map((v) => Number(v.replace(/[^\d.]/g, '')))
    expect(values.length).toBeGreaterThan(0)
    expect(values).toEqual([...values].toSorted((a, b) => b - a))

    // The board carries the same sources, switchable to reachability and revenue per lead (no separate table).
    await expect(report.getByTestId('quality-board').locator('[data-testid^="ranked-row-"]').first()).toBeVisible()
    await expect(report.getByTestId('ranked-metric-revenue_per_lead')).toBeVisible()
    await expect(report.getByTestId('ranked-metric-contactable')).toBeVisible()
  })
})
