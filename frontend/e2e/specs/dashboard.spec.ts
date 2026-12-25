import { expect, test } from '@playwright/test'
import { ALPHA, FOLLOW_UPS } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'

test.describe('Dashboard', () => {
  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
  })

  test('shows one board: figures, funnel, response gauge, queue and sources', async ({ page }) => {
    const board = page.getByTestId('dashboard-board')
    await expect(board).toBeVisible()

    // Each figure lives once: the period tiles, and the decision cards that open the list they count.
    for (const key of ['total', 'new']) {
      await expect(board.getByTestId(`kpi-${key}`), key).toBeVisible()
    }
    for (const key of ['sla', 'hot', 'tasks', 'movement']) {
      await expect(board.getByTestId(`now-${key}`), key).toBeVisible()
    }
    for (const id of ['funnel-card', 'funnel-leak', 'sla-ring', 'work-queue', 'home-performance', 'lead-flow']) {
      await expect(board.getByTestId(id), id).toBeVisible()
    }

    // The old second strip and the manager's duplicate tiles are gone.
    await expect(page.getByTestId('manager-kpis')).toHaveCount(0)
    await expect(page.getByTestId('ops-answers')).toHaveCount(0)
  })

  test('the statistics are real numbers, not placeholders', async ({ page }) => {
    const total = page.getByTestId('kpi-total')
    await expect(total).toBeVisible()

    // 41 leads are seeded for alpha; assert it is a positive number rather than
    // the exact figure, so adding a fixture lead does not break the dashboard test.
    const text = (await total.textContent()) ?? ''
    const value = Number(text.replace(/\D/g, ''))

    expect(value).toBeGreaterThan(0)
  })

  test('each decision card links to the list it names', async ({ page }) => {
    await page.getByTestId('now-tasks-go').click()
    await expect(page).toHaveURL(/\/follow-ups\?bucket=overdue/)
    await expect(page.getByRole('button', { name: /متأخرة/ })).toBeVisible()

    await page.goBack()

    await page.getByTestId('now-hot-go').click()
    // The hot tile counts the 'hot' rule of LeadCounters (open leads only); the named view applies the same rule.
    await expect(page).toHaveURL(/\/leads\?view=hot$/)
    await expect(page.getByRole('heading', { name: 'العملاء المحتملون', level: 1 })).toBeVisible()
  })

  test('the overdue card count matches the follow-ups page', async ({ page }) => {
    const tile = page.getByTestId('now-tasks-count')
    const tileCount = Number(((await tile.textContent()) ?? '').replace(/\D/g, ''))

    expect(tileCount).toBe(FOLLOW_UPS.overdue)

    await page.getByTestId('now-tasks-go').click()
    await expect(page.getByRole('button', { name: `متأخرة ${FOLLOW_UPS.overdue}` })).toBeVisible()
  })

  test('the date filter changes what is counted', async ({ page }) => {
    // The figure, not the whole tile: the card also carries a change
    // percentage, and stripping non-digits from the card glues them together.
    const total = page.getByTestId('kpi-total-value')
    const count = async () => Number(((await total.textContent()) ?? '').replace(/\D/g, ''))

    /*
     * Settle before reading. Both figures used to be read with a single
     * `textContent()` — one before the first query had landed and one straight
     * after switching the filter — so the test was comparing whichever numbers
     * happened to be on screen.
     */
    await expect.poll(count).toBeGreaterThan(0)
    const before = await count()

    await page.getByTestId('range-filter-all').click()

    /*
     * Strictly greater, not "no smaller". The fixtures deliberately hold closed
     * leads older than the default thirty-day window — «عوامل الإغلاق» needs
     * finished journeys to compare — so widening to everything has to find
     * them. The old assertion passed even if the filter did nothing at all.
     */
    await expect.poll(count).toBeGreaterThan(before)
  })

  test('the project filter narrows the figures', async ({ page }) => {
    const total = page.getByTestId('kpi-total')
    const before = Number(((await total.textContent()) ?? '').replace(/\D/g, ''))

    // Filters are options to press, not a list (the shared FilterChips): press the project by its name.
    await page.getByTestId('dashboard-filters-toggle').click()
    await page.getByTestId('project-filter').getByRole('button', { name: ALPHA.projects[0] }).click()

    await expect(async () => {
      const after = Number(((await total.textContent()) ?? '').replace(/\D/g, ''))
      expect(after).toBeLessThan(before)
      expect(after).toBeGreaterThan(0)
    }).toPass({ timeout: 10_000 })
  })

  test('the assignee filter narrows the figures', async ({ page }) => {
    const total = page.getByTestId('kpi-total')
    const before = Number(((await total.textContent()) ?? '').replace(/\D/g, ''))

    await page.getByTestId('dashboard-filters-toggle').click()
    await page.getByTestId('owner-filter').getByRole('button', { name: ALPHA.rep1.name }).click()

    await expect(async () => {
      const after = Number(((await total.textContent()) ?? '').replace(/\D/g, ''))
      expect(after).toBeLessThan(before)
    }).toPass({ timeout: 10_000 })
  })

  test('a sales rep sees a narrower dashboard than an admin', async ({ page }) => {
    const adminTotal = Number(
      ((await page.getByTestId('kpi-total').textContent()) ?? '').replace(/\D/g, ''),
    )

    await signInAs(page, ALPHA.rep1.email)

    const repTotal = Number(
      ((await page.getByTestId('kpi-total').textContent()) ?? '').replace(/\D/g, ''),
    )

    expect(repTotal).toBeLessThan(adminTotal)

    // And the navigation a rep has no business seeing is simply absent. Exact names:
    // the journey strip's "ينتظر الفريق" is a rep's own link, not the Team page.
    await expect(page.getByRole('link', { name: 'التقارير', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'مصادر العملاء', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'الفريق', exact: true })).toHaveCount(0)
  })
})
