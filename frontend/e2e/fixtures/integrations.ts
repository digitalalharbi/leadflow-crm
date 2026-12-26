import { expect, type Page } from '@playwright/test'

/** Opens a channel's detail from its card on the integrations centre; an ad platform opens its own connection drawer. */
export async function openChannel(page: Page, key: string) {
  // A platform still waiting for the owner's keys sits behind the one waiting strip.
  const open = page.getByTestId(`open-${key}`)
  await expect(page.getByTestId('channel-cards')).toBeVisible()
  if (!(await open.count())) await page.getByTestId('waiting-owner').getByRole('button').click()
  await open.click()
  const ads = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x']

  await expect(page.getByTestId(ads.includes(key) ? 'ad-connection-drawer' : 'channel-drawer')).toBeVisible()
}
