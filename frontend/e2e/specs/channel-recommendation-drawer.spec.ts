import { expect, test } from '@playwright/test'
import { apiGet, apiGetRaw, apiLogin } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { openChannel } from '../fixtures/integrations'
import { authenticateAs } from '../fixtures/pages'
import { artisan, resetFixtures } from '../fixtures/seed'

/** Two refused mail logins, written the way the sender leaves them, in the fixture workspace only. */
const refuseMail = () => {
  const code = `
    $t = \\App\\Models\\Tenant::where('slug', '${ALPHA.slug}')->firstOrFail();
    app(\\App\\Support\\TenantContext::class)->withTenant($t, function () {
      $lead = \\App\\Models\\Lead::query()->orderBy('id')->firstOrFail();
      for ($i = 0; $i < 2; $i++) {
        \\App\\Models\\LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'email', 'provider' => 'smtp', 'body' => 'x', 'subject' => 's',
          'status' => 'failed', 'sent_at' => null, 'failed_at' => now(), 'failure_reason' => '535 5.7.8 Username and password not accepted']);
      }
    });`
  artisan(['tinker', `--execute=${code}`], { BCRYPT_ROUNDS: '4' })
}

const WIDTHS = [320, 390, 768, 1440]
const ROLES = [
  { name: 'admin', email: ALPHA.admin.email },
  { name: 'marketing_manager', email: ALPHA.marketing.email },
  { name: 'manager', email: ALPHA.manager.email },
] as const

/**
 * The channel drawer's recommended step: who sees the approval button (the server's own rule: whoever may edit
 * integrations), that the drawer never scrolls sideways at any width, and that the card's failed count is the list it opens.
 */
test.describe('Channel drawer: recommended step, by role and width', () => {
  test.describe.configure({ mode: 'serial' })
  test.beforeAll(() => { resetFixtures(); refuseMail() })
  test.afterAll(() => resetFixtures())

  for (const role of ROLES) {
    test(`${role.name}: the button follows integrations.edit; no sideways scroll at 320, 390, 768, 1440`, async ({ page }) => {
      const session = await apiLogin(role.email)
      const me = await apiGet<{ permissions?: string[] }>(session, '/api/v1/auth/me').catch(() => ({ permissions: undefined }))
      if (role.name === 'manager') {
        // The legacy manager role has no integrations at all: the server refuses the board and the page offers no step.
        expect((await apiGetRaw(session, '/api/v1/integrations/hub')).status()).toBe(403)
        await session.dispose()
        await authenticateAs(page, role.email)
        for (const width of WIDTHS) {
          await page.setViewportSize({ width, height: 800 })
          await page.goto('/integrations')
          await expect(page.getByTestId('channel-recommendation')).toHaveCount(0)
          expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), `page scrolls sideways at ${width}px`).toBeLessThanOrEqual(0)
          await page.screenshot({ path: `/tmp/m3shots/manager-${width}.png` })
        }
        return
      }
      const hub = await apiGet<{ channels: Array<{ key: string; failed: number; recommended?: { action: string } | null }> }>(session, '/api/v1/integrations/hub')
      const failures = await apiGet<{ failures?: unknown[] }>(session, '/api/v1/integrations/hub/failures?channel=email').catch(() => ({ failures: [] }))
      await session.dispose()

      const email = hub.channels.find((c) => c.key === 'email')!
      // A role that cannot see the leads those messages belong to is told nothing about them: no failures, no recommendation.
      const sees = ['admin'].includes(role.name)
      if (sees) expect(email.recommended?.action, 'the hub recommends a step for the refused mail login').toBe('fix_channel')
      else expect(email.recommended ?? null).toBeNull()
      // The card count is the list it opens.
      expect(email.failed).toBe((failures.failures ?? []).length)

      const mayEdit = (me.permissions ?? []).includes('integrations.edit')
      await authenticateAs(page, role.email)

      for (const width of WIDTHS) {
        await page.setViewportSize({ width, height: width < 768 ? 800 : 900 })
        await page.goto('/integrations')
        if (!sees) {
          // Nothing to recommend and no drawer to put it in: the page itself must still fit and show no recommendation.
          await expect(page.getByTestId('channel-board')).toBeVisible()
          await expect(page.getByTestId('channel-recommendation')).toHaveCount(0)
          expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), `page scrolls sideways at ${width}px`).toBeLessThanOrEqual(0)
          await page.screenshot({ path: `/tmp/m3shots/${role.name}-${width}.png` })
          continue
        }
        await openChannel(page, 'email')
        await expect(page.getByTestId('send-down')).toBeVisible()
        if (mayEdit) await expect(page.getByTestId('channel-recommendation')).toBeVisible()
        else await expect(page.getByTestId('channel-recommendation')).toHaveCount(0)

        const over = await page.evaluate(() => {
          const wide = [...document.querySelectorAll<HTMLElement>('[data-testid="channel-drawer"], [data-testid="channel-drawer"] *')]
            .filter((el) => el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== 'visible' && getComputedStyle(el).overflowX !== 'hidden')
            .map((el) => el.getAttribute('data-testid') ?? el.tagName)
          return { page: document.documentElement.scrollWidth - window.innerWidth, wide }
        })
        expect(over.page, `page scrolls sideways at ${width}px`).toBeLessThanOrEqual(0)
        expect(over.wide, `something inside the drawer scrolls sideways at ${width}px`).toEqual([])

        await page.screenshot({ path: `/tmp/m3shots/${role.name}-${width}.png` })
      }
    })
  }
})
