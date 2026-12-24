import { expect, test, type Page } from '@playwright/test'
import { apiLogin } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The visits calendar on the narrowest phones: 320, 360 and 390 px, in day, week and month.
 *
 * A customer with a very long, unbroken name has a visit today; the page must never scroll sideways, nothing inside the
 * calendar may be drawn past the screen edge, and the long name is clipped (ellipsis, full name on hover), not wrapped
 * off-screen. The month grid keeps seven columns and each day cell clips what does not fit.
 */
const WIDTHS = [320, 360, 390]
const LONG = 'عبدالرحمنبنمحمدبنعبداللهبنسلطانالقحطانيالعتيبيالدوسريالحربي'

async function overflow(page: Page, width: number): Promise<string[]> {
  return page.evaluate((w) => {
    const found: string[] = []
    const doc = document.documentElement

    if (doc.scrollWidth > doc.clientWidth + 1) found.push(`page scrolls sideways (${doc.scrollWidth} > ${doc.clientWidth})`)

    for (const el of Array.from(document.querySelectorAll<HTMLElement>('[data-testid="visits-calendar"] *'))) {
      const box = el.getBoundingClientRect()
      if (box.width > 0 && (box.right > w + 1 || box.left < -1)) found.push(`past the edge (${Math.round(box.left)}..${Math.round(box.right)}): ${el.tagName.toLowerCase()}[${el.getAttribute('data-testid') ?? ''}]`)
    }

    return found
  }, width)
}

test.describe('Visits calendar on narrow phones', () => {
  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  for (const width of WIDTHS) {
    test(`${width}px: no sideways scroll, long names are clipped`, async ({ page }) => {
      await page.setViewportSize({ width, height: 800 })
      const admin = await apiLogin(ALPHA.admin.email)

      try {
        const created = await admin.context.post('/api/v1/leads', { data: { full_name: LONG, phone: `0507${String(Date.now()).slice(-6)}` } })
        expect(created.ok(), await created.text()).toBeTruthy()
        const id = (await created.json()).data.lead.id as string
        const booked = await admin.context.post('/api/v1/appointments', { data: { lead_id: id, scheduled_at: new Date(Date.now() + 5 * 60_000).toISOString() } })
        expect(booked.ok(), await booked.text()).toBeTruthy()
      } finally {
        await admin.dispose()
      }

      await authenticateAs(page, ALPHA.admin.email)
      await page.goto('/visits')
      await page.getByTestId('tab-calendar').click()
      await expect(page.getByTestId('visits-calendar')).toBeVisible()

      for (const view of ['month', 'week', 'day'] as const) {
        await page.getByTestId(`cal-view-${view}`).click()
        await expect(page.getByTestId(view === 'month' ? 'cal-month' : 'cal-range')).toBeVisible()
        expect(await overflow(page, width), `${view} at ${width}px`).toEqual([])
      }

      // The day view lists the visit: the name is clipped by CSS, the full name stays in the title.
      const name = page.getByTestId('visit-lead').first()
      await expect(name).toHaveAttribute('title', LONG)
      expect(await name.evaluate((el) => getComputedStyle(el).textOverflow)).toBe('ellipsis')
    })
  }
})
