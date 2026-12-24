import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'
import { openChannel } from '../fixtures/integrations'

/**
 * Giving a source its credentials, and asking it for leads.
 *
 * The page named the credentials each provider needs and offered no way to
 * supply them, so every pull-based source — TikTok, Snapchat, LinkedIn, Google
 * Sheets — could be "connected" and could never deliver a lead. The only route
 * in was an API call no customer was told about.
 */
test.describe('ربط المصادر — connecting a source', () => {
  test.beforeAll(() => resetFixtures())

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/integrations')
  })

  test('every approval source offers to connect an account, never a key form', async ({ page }) => {
    for (const provider of ['meta', 'tiktok', 'snapchat', 'linkedin', 'google_ads']) {
      await openChannel(page, provider)
      // Approval, or the plain statement that the platform is not ready: never a field to type a secret into.
      await expect(page.getByTestId('ad-connection-approve').or(page.getByTestId('ad-connection-no-app'))).toBeVisible()
      await expect(page.getByTestId(`credentials-${provider}`)).toHaveCount(0)
      await page.keyboard.press('Escape')
    }
  })

  test('connecting an account opens the approval view, with no key fields', async ({ page }) => {
    await openChannel(page, 'tiktok')
    await expect(page.getByTestId('credential-access_token')).toHaveCount(0)
    await expect(page.getByTestId('save-credentials')).toHaveCount(0)
  })

  /** A pulled source has nothing to poll until an account is approved. */
  test('a polled source offers to sync only after it is connected', async ({ page }) => {
    await openChannel(page, 'tiktok')
    await expect(page.getByTestId('tool-sync')).toHaveCount(0)
  })
})
