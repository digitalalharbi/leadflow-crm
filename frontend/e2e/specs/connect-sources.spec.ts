import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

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

    /*
     * The connection cards moved behind one press.
     *
     * The page now opens on the grid, which answers the question anybody
     * arrives with — is anything still coming in — and the cards, the secrets
     * and the delivery log are the evidence you open after it has told you
     * something is wrong. The capability is unchanged; it is one click further
     * in, so the tests go through that click rather than around it.
     */
    await page.getByTestId('toggle-integration-detail').click()
    await expect(page.getByTestId('integration-detail')).toBeVisible()
  })

  test('every approval source offers to connect an account, never a key form', async ({ page }) => {
    for (const provider of ['meta', 'tiktok', 'snapchat', 'linkedin', 'google_ads']) {
      await expect(page.getByTestId(`account-${provider}`)).toBeVisible()
      await expect(page.getByTestId(`credentials-${provider}`)).toHaveCount(0)
    }
  })

  test('connecting an account opens the approval view, with no key fields', async ({ page }) => {
    await page.getByTestId('account-tiktok').click()
    await expect(page.getByTestId('credential-access_token')).toHaveCount(0)
    await expect(page.getByTestId('save-credentials')).toHaveCount(0)
  })

  /** A pulled source has nothing to poll until an account is approved. */
  test('a polled source offers to sync only after it is connected', async ({ page }) => {
    await expect(page.getByTestId('sync-tiktok')).toHaveCount(0)
  })
})
