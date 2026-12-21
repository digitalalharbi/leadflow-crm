import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/** Branded email layouts in two languages, and a campaign's audience narrowed by source — nothing is sent to anyone. */
test.describe('Email gallery and campaigns', () => {
  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  test.beforeEach(async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
  })

  test('a layout is filtered by language and added once, switched off', async ({ page }) => {
    await page.goto('/emails?tab=gallery')
    await expect(page.getByTestId('email-gallery')).toBeVisible()
    await expect(page.getByTestId('gallery-grid').locator('[data-testid^="gallery-gallery_"]')).toHaveCount(8)

    await page.getByTestId('gallery-language').getByRole('radio', { name: 'إنجليزي' }).click()
    await expect(page.getByTestId('gallery-grid').locator('[data-testid^="gallery-gallery_"]')).toHaveCount(4)
    await expect(page.getByTestId('gallery-gallery_welcome_ar')).toHaveCount(0)

    await page.getByTestId('gallery-gallery_welcome_en').getByTestId('gallery-add').click()
    await expect(page.getByTestId('gallery-gallery_welcome_en').getByTestId('gallery-installed')).toBeVisible()
  })

  test('the audience follows the source chip', async ({ page }) => {
    await page.goto('/emails?tab=campaigns')
    await expect(page.getByTestId('campaigns-panel')).toBeVisible()
    await expect(page.getByTestId('campaign-audience')).toBeVisible()

    await page.getByTestId('campaign-platform-snapchat').click()
    await expect(page.getByTestId('campaign-platform-snapchat')).toHaveAttribute('aria-pressed', 'true')
    await expect(page.getByTestId('campaign-audience')).toBeVisible()

    await page.getByTestId('campaign-platform-all').click()
    await expect(page.getByTestId('campaign-platform-all')).toHaveAttribute('aria-pressed', 'true')
  })
})
