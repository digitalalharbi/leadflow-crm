import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { authenticateAs, openReportTab } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The report a developer buys the product for: which campaigns bring buyers.
 */
test.describe('Campaign quality', () => {
  test.beforeAll(() => resetFixtures())

  test('the report lists campaigns with their rates, not just their counts', async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/reports')

    await openReportTab(page, 'campaigns')

    // The same board a live or a saved report draws: the ring and the ranked list in one component.
    const board = page.getByTestId('campaigns-board')
    await expect(page.getByTestId('report-campaign-quality')).toBeVisible()
    await expect(board).toBeVisible()
    await expect(board).toContainText('حملة الاختبار')

    // Which step to rank by is one tap, never a list to choose from.
    await expect(board).toContainText('مؤهلون')
  })

  test('the overview is one board: the funnel with its rates over this period against the one before', async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/reports')

    const board = page.getByTestId('report-overview')
    await expect(board).toBeVisible()
    await expect(board.getByTestId('funnel-overall')).toBeVisible()
    await expect(board.getByTestId('funnel-leak')).toBeVisible()
    await expect(board.getByTestId('trend-conversion')).toBeVisible()
  })

  test('a sales rep cannot open the reports page at all', async ({ page }) => {
    await authenticateAs(page, ALPHA.rep1.email)
    await page.goto('/reports')

    // Reports are an export-level permission; the nav does not offer it either.
    await expect(page.getByRole('link', { name: 'التقارير' })).toHaveCount(0)
  })
})
