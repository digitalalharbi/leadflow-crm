import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'

/** On a phone the readiness screen is rows that open to their evidence, not a stack of cards: it fits a few screens and never scrolls sideways. */
test.describe('Readiness on a phone', () => {
  for (const width of [320, 390]) {
    test(`${width}px: no sideways scroll, at most five screens tall, rows closed until opened`, async ({ page }) => {
      await authenticateAs(page, ALPHA.admin.email)
      await page.setViewportSize({ width, height: 800 })
      await page.goto('/readiness')
      await expect(page.getByTestId('readiness-items')).toBeVisible()

      const m = await page.evaluate(() => ({ over: document.documentElement.scrollWidth - innerWidth, screens: document.documentElement.scrollHeight / innerHeight }))
      expect(m.over).toBeLessThanOrEqual(0)
      expect(m.screens).toBeLessThanOrEqual(5)

      const first = page.getByTestId('readiness-items').locator(':scope > details').first()
      await expect(first).not.toHaveAttribute('open', '')
      await first.locator(':scope > summary').click()
      await expect(first).toHaveAttribute('open', '')
    })
  }
})
