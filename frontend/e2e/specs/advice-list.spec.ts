import { expect, test } from '@playwright/test'
import { apiGet, apiGetRaw, apiLogin } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { artisan } from '../fixtures/seed'

interface Row { level: string; what: { leads: number }; href: string }

/**
 * The campaign-advice list with real rows (a low-quality campaign, its source and its ad): every row opens exactly the
 * leads it counted, and the list fits a phone at every width we ship.
 */
test.describe('Campaign advice list', () => {
  test.beforeAll(() => {
    artisan(['leadflow:seed-e2e', '--with-advice'], { BCRYPT_ROUNDS: '4' })
  })

  test('each row opens the leads it counted, in the same period', async () => {
    const session = await apiLogin(ALPHA.admin.email)
    try {
      const { advice } = await apiGet<{ advice: Row[] }>(session, '/api/v1/campaigns/advice?days=30')
      expect(advice.map((r) => r.level).sort()).toEqual(['ad', 'campaign', 'source', 'source'])

      for (const row of advice) {
        const response = await apiGetRaw(session, `/api/v1${row.href}&per_page=100`)
        expect((await response.json()).meta.total, `${row.level} row`).toBe(row.what.leads)
      }
    } finally {
      await session.dispose()
    }
  })

  for (const width of [320, 390, 768, 1440]) {
    test(`the rows fit the screen at ${width}px with no sideways scroll`, async ({ page }) => {
      await page.setViewportSize({ width, height: width < 768 ? 844 : 900 })
      await signInAs(page, ALPHA.admin.email)
      await page.goto('/reports?tab=marketing')
      await expect(page.getByTestId('advice-row')).toHaveCount(4)

      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
      expect(overflow).toBeLessThanOrEqual(0)

      const list = await page.getByTestId('campaign-advice').boundingBox()
      for (const row of await page.getByTestId('advice-row').all()) {
        const box = await row.boundingBox()
        expect(box && list && box.x >= list.x - 1 && box.x + box.width <= list.x + list.width + 1).toBe(true)
      }
    })
  }
})
