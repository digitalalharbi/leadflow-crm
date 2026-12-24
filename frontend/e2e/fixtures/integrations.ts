import { expect, type Page } from '@playwright/test'

/** Opens a channel's detail from its card on the integrations centre; an ad platform opens its own connection drawer. */
export async function openChannel(page: Page, key: string) {
  await page.getByTestId(`open-${key}`).click()
  const ads = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x']

  await expect(page.getByTestId(ads.includes(key) ? 'ad-connection-drawer' : 'channel-drawer')).toBeVisible()
}
