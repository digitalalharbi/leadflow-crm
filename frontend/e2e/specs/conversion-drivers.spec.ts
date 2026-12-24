import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * Does any of it actually predict a sale?
 *
 * Every other report measures effort — how fast the team called, what the
 * scoring engine thought, how many leads a platform sent. None of them says
 * whether the effort paid, and a workspace cannot act on a speed figure until
 * it knows speed is worth paying for.
 */
test.describe('عوامل الإغلاق — conversion drivers', () => {
  test.beforeAll(() => resetFixtures())

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/reports')
    await page.getByRole('button', { name: 'عوامل الإغلاق' }).click()

    /*
     * Reports opens on the last thirty days, like the dashboard. A win rate
     * only counts leads old enough to have converted, and most of those are
     * older than the window, so the drivers are read over all time.
     */
    await page.getByTestId('report-range-all').click()
  })

  test('speed is measured against the outcome, not against itself', async ({ page }) => {
    const card = page.getByTestId('drivers-board')

    await expect(card).toBeVisible()
    await expect(card).toContainText('خلال 5 دقائق')
    await expect(card).toContainText('بعد أكثر من يوم')
    // The bucket that is usually the largest and always the worst performing.
    await expect(card).toContainText('ما تم التواصل')
  })

  test('the score bands are one chip away and report their own win rate', async ({ page }) => {
    const card = page.getByTestId('drivers-board')

    await card.getByTestId('drivers-dim-score').click()
    await expect(card).toContainText('تقييم 80 فأكثر')
    await expect(card).toContainText('تقييم أقل من 20')
    await expect(card).toContainText('%')
  })

  /** The cohort cut is a note behind an icon, never a line of text: it is still on the page for a reader who asks. */
  test('the board states the cohort it was cut from', async ({ page }) => {
    await expect(page.getByTestId('drivers-board').getByRole('button', { name: /يشمل العملاء الذين وصلوا قبل/ })).toBeVisible()
  })

  /** A band nobody landed in has no win rate, so it shows a dash. A band with leads and no wins is a real 0%. */
  test('an empty band is a dash, never a zero', async ({ page }) => {
    const card = page.getByTestId('drivers-board')
    await card.getByTestId('ranked-metric-win_rate').click()
    await expect(card.getByTestId('ranked-list')).toContainText('—')
  })
})
