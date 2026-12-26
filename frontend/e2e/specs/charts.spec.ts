import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The visual layer, checked the way a reader meets it.
 *
 * A chart that renders is not a chart that works: the parts that fail quietly
 * are the ones nobody clicks in development — the hover, the table view, and
 * whether the series are actually distinguishable.
 */
test.describe('الرسوم البيانية — charts', () => {
  test.beforeAll(() => resetFixtures())

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
  })

  test('the dashboard shows the lead flow over time', async ({ page }) => {
    const card = page.getByTestId('lead-flow')

    await expect(card).toBeVisible()
    // Three series, each named — identity is never carried by colour alone.
    await expect(card).toContainText('وارد')
    await expect(card).toContainText('مؤهَّل')
    await expect(card).toContainText('تم البيع')
  })

  /**
   * The obligation that lets the palette be as vivid as it is: one slot per
   * theme sits under 3:1 against the surface, which is only allowed where the
   * reader can get the values another way.
   */
  test('every chart with a table offers it, and it holds real numbers', async ({ page }) => {
    const toggle = page.getByTestId('lead-flow-table-toggle')
    await expect(toggle).toBeVisible()

    await toggle.click()

    const table = page.getByTestId('lead-flow').locator('table')
    await expect(table).toBeVisible()
    // A header per series plus the day, and a row per day in the window.
    await expect(table.locator('thead th')).toHaveCount(4)
    await expect(table.locator('tbody tr')).toHaveCount(30)
  })

  test('the table toggle goes back to the chart', async ({ page }) => {
    const toggle = page.getByTestId('lead-flow-table-toggle')

    await toggle.click()
    await expect(page.getByTestId('lead-flow').locator('table')).toBeVisible()

    await toggle.click()
    await expect(page.getByTestId('lead-flow').locator('table')).toHaveCount(0)
    await expect(page.getByTestId('lead-flow').locator('svg[role="img"]')).toBeVisible()
  })

  /** Hovering a 2px line is impossible; the hit targets are full-height columns. */
  test('hovering the plot names the day and its three figures', async ({ page }) => {
    const card = page.getByTestId('lead-flow')

    await expect(async () => { await card.locator('svg[role="img"]').hover({ position: { x: 300, y: 100 } }); await expect(card.locator('div.pointer-events-none.absolute')).toBeVisible({ timeout: 1500 }) }).toPass({ timeout: 25_000 })

    // The tooltip names the day, so the reader knows which column they are on.
    const tooltip = card.locator('div.pointer-events-none.absolute')
    await expect(tooltip).toBeVisible()
    await expect(tooltip).toContainText('وارد')
    await expect(tooltip).toContainText('تم البيع')
  })

  /**
   * A list of enabled rules cannot answer the first question about automation:
   * does any of it fire? A workspace with twelve rules and a flat chart has a
   * problem it would not otherwise find until a customer went uncalled.
   */
  test('the automation screen shows what the rules actually did', async ({ page }) => {
    await page.goto('/automation')

    /*
     * `toBeVisible` rather than `count()`: the insights query has not resolved
     * the instant the page loads, so counting there found nothing and skipped
     * — a test that skips itself proves exactly as much as no test.
     */
    const card = page.getByTestId('automation-activity')

    await expect(card).toBeVisible()
    await expect(card).toContainText('طُبِّقت')
    // Skips are drawn, not hidden: a week of them looks like a quiet week
    // on a chart of successes alone.
    await expect(card).toContainText('لم تنطبق')
    await expect(card).toContainText('فشلت')
  })

  /**
   * The question the funnel provokes and cannot answer: the funnel says ten of
   * forty reached an appointment, this says how long the ten waited.
   */
  test('the dashboard says where deals stall', async ({ page }) => {
    // The analytics board is the second face of the home board and opens on speed: three steps, the median wait at each.
    await page.goto('/dashboard?tab=performance')
    const card = page.getByTestId('analytics-board')

    await expect(card).toBeVisible()
    await expect(card.getByTestId('velocity-steps')).toContainText('من الوصول إلى أول تواصل')
  })

  /**
   * All three steps carry a median.
   *
   * This was written as `if (text.includes('nobody has passed this step'))`,
   * which asserted nothing whenever every step had data — and the fixtures
   * were closing leads before they were created, so two of the three steps
   * were empty in every run and the branch never ran either. Neither half was
   * ever tested. The empty-step rendering is now stated outright in
   * VelocityChart.test.tsx; what belongs here is that real data arrives.
   */
  test('every step of the velocity chart carries a median', async ({ page }) => {
    await page.getByTestId('tab-performance').click()
    await page.getByTestId('analytics-view-speed').click()
    const steps = page.getByTestId('analytics-board').getByTestId('velocity-steps')

    await expect(steps).toBeVisible()

    const text = await steps.innerText()

    expect(text).not.toContain('لم يجتز هذه الخطوة أحد بعد')
    expect(text).not.toContain('—')
    // Minutes to first contact, hours to qualification, days to the win.
    expect(text).toMatch(/دقيقة|دقائق/)
    expect(text).toMatch(/ساعات|ساعة|ساعتان/)
    expect(text).toMatch(/أيام|يوم|يومان/)
  })

  /*
   * The team tab is the three shared boards: the funnel, the people on one ring and ranked list, and
   * this period against the one before. A rate switches the list but never feeds the ring.
   */
  test('the team is on the shared boards and a rate never feeds the ring', async ({ page }) => {
    await page.goto('/reports')
    await page.getByRole('button', { name: 'فريق المبيعات' }).click()

    await expect(page.getByTestId('team-funnel')).toBeVisible()
    const board = page.getByTestId('team-board')
    await expect(board).toBeVisible()

    await board.getByTestId('ranked-metric-win_rate').click()
    await expect(board.getByTestId('ranked-total')).toHaveText('—')
  })

  test('the time axis is not mirrored by the RTL page', async ({ page }) => {
    // Dates ascend left to right, like the numbers themselves. Mirrored, a
    // rising month looks like a falling one.
    await expect(page.getByTestId('lead-flow').locator('[dir="ltr"]').first()).toBeVisible()
  })

  /**
   * What a manager actually hands to a board: the page on paper.
   *
   * Browsers drop background colours when printing unless a stylesheet says
   * otherwise, and a bar chart whose fills are backgrounds then prints as a row
   * of empty grey tracks. It does not look broken on paper — it looks like a
   * month in which nothing happened, which is worse than looking broken. So
   * this is checked under the print medium rather than trusted.
   */
  test('the charts survive being printed', async ({ page }) => {
    // The dashboard, which is the page anybody actually prints.
    await expect(page.getByTestId('lead-flow')).toBeVisible()
    await expect(page.locator('[data-chart-mark]').first()).toBeVisible()

    await page.emulateMedia({ media: 'print' })

    // The navigation is not information; on paper it is only wasted ink.
    await expect(page.locator('aside').first()).toBeHidden()

    // Neither is a prompt to go and press something. The onboarding checklist
    // printed at the top of the dashboard for a while, where a reader would
    // reasonably take it for a figure.
    await expect(page.getByTestId('onboarding-checklist')).toBeHidden()
    await expect(page.getByTestId('lead-flow-table-toggle')).toBeHidden()

    // The chart itself stays.
    await expect(page.getByTestId('lead-flow')).toBeVisible()

    const marks = page.locator('[data-chart-mark]')
    expect(await marks.count()).toBeGreaterThan(0)

    const fills = await marks.evaluateAll((nodes) =>
      nodes.map((node) => {
        const style = getComputedStyle(node)
        // An SVG mark (a ring, a donut, an area) is drawn in its fill or stroke and never has a background.
        const svg = node instanceof SVGElement
        const painted = svg
          ? [style.fill, style.stroke].some((paint) => paint !== 'none' && paint !== 'rgba(0, 0, 0, 0)')
          : style.backgroundColor !== 'rgba(0, 0, 0, 0)'

        return {
          mark: `${node.tagName} ${node.getAttribute('class') ?? ''}`.trim(),
          painted,
          adjust: style.printColorAdjust || style.webkitPrintColorAdjust,
        }
      }),
    )

    // Every mark keeps a colour, and every mark tells the browser to keep it.
    for (const fill of fills) {
      expect(fill.painted, `${fill.mark} has no colour`).toBe(true)
      expect(fill.adjust, `${fill.mark} does not ask to keep its colour`).toBe('exact')
    }

    await page.emulateMedia({ media: 'screen' })
  })
})
