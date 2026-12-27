import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs, openReportTab } from '../fixtures/pages'

/**
 * Reports is five questions sharing one period.
 *
 * The thing worth protecting is that last part: a manager sets a date range to
 * ask about campaigns, switches to the team tab, and the period must still be
 * the one they chose. A tab that resets the filters makes the page a set of
 * unrelated reports that happen to live on one screen.
 */
test.describe('Reports', () => {
  // The workspace is in Riyadh and so are its people: with the runner's UTC clock, "today" is a day behind from midnight to 03:00.
  test.use({ timezoneId: 'Asia/Riyadh' })

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/reports')
    await expect(page.getByRole('heading', { name: 'التقارير', level: 1 })).toBeVisible()
  })

  test('every tab is reachable and renders its own report', async ({ page }) => {
    await expect(page.getByTestId('tab-overview')).toBeVisible()

    await openReportTab(page, 'campaigns')
    await expect(page.getByTestId('tab-campaigns')).toHaveAttribute('aria-current', 'true')

    await openReportTab(page, 'platforms')
    await expect(page.getByTestId('tab-platforms')).toHaveAttribute('aria-current', 'true')

    await openReportTab(page, 'team')
    await expect(page.getByTestId('tab-team')).toHaveAttribute('aria-current', 'true')

    await openReportTab(page, 'lost')
    await expect(page.getByTestId('tab-lost')).toHaveAttribute('aria-current', 'true')
  })

  test('the period survives switching tabs', async ({ page }) => {
    const from = page.getByTestId('report-date-from')
    await from.fill('2026-01-01')

    await openReportTab(page, 'team')
    await expect(from).toHaveValue('2026-01-01')

    await openReportTab(page, 'campaigns')
    await expect(from).toHaveValue('2026-01-01')
  })

  test('the empty date field shows a hint a reader can read', async ({ page }) => {
    // Chromium renders its own Arabic date hint as reversed, unshaped text, so
    // the field has to supply its own. Asserting the readable one is present
    // is the only way this regression is visible to a test at all.
    await expect(page.getByText('من', { exact: true }).first()).toBeVisible()
    await expect(page.getByText('إلى', { exact: true }).first()).toBeVisible()
  })

  test('filters can be cleared once they are set', async ({ page }) => {
    await page.getByTestId('report-date-from').fill('2026-01-01')

    const clear = page.getByTestId('report-clear')
    await expect(clear).toBeVisible()
    await clear.click()

    await expect(page.getByTestId('report-date-from')).toHaveValue('')
  })

  test('the team report measures people without ranking them', async ({ page }) => {
    await openReportTab(page, 'team')

    // Every rep who owns a lead appears on the people board (ring and ranked list). Scoped to it: the name is also
    // one of the owner filter's options.
    await expect(page.getByTestId('team-board').getByText(ALPHA.rep1.name).first()).toBeVisible()

    // And deliberately no league position: the report is measurements, not a
    // scoreboard, and a rank column is how that turns into one.
    await expect(page.getByText('الترتيب')).toHaveCount(0)
  })
})
