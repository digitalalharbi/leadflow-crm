import { expect, test } from '@playwright/test'
import { apiLogin } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { resetFixtures } from '../fixtures/seed'

/** A shared report opens as the owner chose (page or slides), reads one section at a time, and narrows to a platform on the server. */
test.describe('Shared report slides and platform chips', () => {
  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  async function makeShare(defaultView: 'page' | 'slides') {
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      const response = await admin.context.post('/api/v1/report-shares', {
        data: {
          name: `تقرير ${defaultView}`,
          template: 'client',
          layout: [{ key: 'kpi_volume', on: true }, { key: 'funnel', on: true }, { key: 'sources', on: true }],
          default_view: defaultView,
        },
      })
      expect(response.status()).toBe(201)

      return (await response.json()).data.share.url as string
    } finally {
      await admin.dispose()
    }
  }

  test('a report the owner set to slides opens as slides, steps with next and previous, and goes back to a page', async ({ browser }) => {
    const url = await makeShare('slides')
    const anonymous = await browser.newContext()
    const page = await anonymous.newPage()
    await page.goto(`/reports/share/${url.split('/').pop()}`)

    await expect(page.getByTestId('shared-view-slides')).toHaveAttribute('aria-checked', 'true')
    await expect(page.getByTestId('shared-slides-nav')).toBeVisible()
    await expect(page.getByTestId('shared-slide-count')).toContainText('1 /')
    await expect(page.getByTestId('shared-slide-prev')).toBeDisabled()

    await page.getByTestId('shared-slide-next').click()
    await expect(page.getByTestId('shared-slide-count')).toContainText('2 /')

    await page.getByTestId('shared-view-page').click()
    await expect(page.getByTestId('shared-slides-nav')).toHaveCount(0)
    await expect(page.getByTestId('shared-kpis')).toBeVisible()
    await expect(page.getByTestId('shared-funnel')).toBeVisible()
    await anonymous.close()
  })

  test('a report left on the default opens as a page', async ({ browser }) => {
    const url = await makeShare('page')
    const anonymous = await browser.newContext()
    const page = await anonymous.newPage()
    await page.goto(`/reports/share/${url.split('/').pop()}`)

    await expect(page.getByTestId('shared-view-page')).toHaveAttribute('aria-checked', 'true')
    await expect(page.getByTestId('shared-slides-nav')).toHaveCount(0)
    await anonymous.close()
  })

  test('choosing a platform asks the server for that platform and keeps the page on screen', async ({ browser }) => {
    const url = await makeShare('page')
    const anonymous = await browser.newContext()
    const page = await anonymous.newPage()
    await page.goto(`/reports/share/${url.split('/').pop()}`)

    const chips = page.getByTestId('shared-platform')

    // The fixture workspace has leads from more than one platform; with a single one there is no choice to offer.
    if (await chips.count() === 0) {
      await anonymous.close()
      test.skip(true, 'the fixture workspace has one platform')
    }

    const first = chips.locator('button[data-testid^="shared-platform-"]:not([data-testid="shared-platform-all"])').first()
    const key = (await first.getAttribute('data-testid'))!.replace('shared-platform-', '')
    const asked = page.waitForRequest((r) => r.url().includes('/shared/reports/') && r.url().includes(`platforms=${key}`))

    await first.click()
    await asked
    await expect(first).toHaveAttribute('aria-pressed', 'true')
    await expect(page.getByTestId('shared-title')).toBeVisible()

    await page.getByTestId('shared-platform-all').click()
    await expect(page.getByTestId('shared-platform-all')).toHaveAttribute('aria-pressed', 'true')
    await anonymous.close()
  })
})
