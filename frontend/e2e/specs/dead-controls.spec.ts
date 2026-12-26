import { expect, test, type Page } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * A control that does nothing is a defect. On the automation, agents, settings, team and profile screens every visible button
 * is pressed once, as the admin (a control that is already the chosen one is left alone); a press that changes nothing (no page change, no request, no new element, no navigation) fails.
 * Presses that destroy, send or spend are skipped by label: they are covered where their confirmation is.
 */
const ROUTES = ['/automation', '/agents', '/users', '/access', '/settings/profile', '/notifications', ...['general', 'branding', 'leads', 'scoring', 'qualify', 'alerts', 'approvals', 'delivery', 'privacy', 'subscription'].map((s) => `/settings?s=${s}`)]
const SKIP = /حذف|إزالة|إلغاء الاشتراك|تسجيل الخروج|خروج|إرسال|أرسل|ارسال|حظر|تعطيل|إيقاف الكل|delete|remove|sign out|log out|send|revoke|إنهاء|سحب|قطع|فصل/i

async function probe(page: Page, route: string) {
  await page.goto(route)
  await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => undefined)
  await page.waitForTimeout(400)

  const dead: string[] = []
  const labels = await page.locator('main button:visible, [role="main"] button:visible').evaluateAll((els) =>
    els.map((el, i) => ({ i, text: (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40), disabled: (el as HTMLButtonElement).disabled || ['aria-selected', 'aria-pressed', 'aria-checked', 'aria-current'].some((a) => ['true', 'page', 'step'].includes(el.getAttribute(a) ?? '')) })),
  )

  for (const { i, text, disabled } of labels.slice(0, 40)) {
    if (disabled || SKIP.test(text)) continue
    if (page.url().indexOf(route.split('?')[0]) < 0) await page.goto(route)
    const button = page.locator('main button:visible, [role="main"] button:visible').nth(i)
    if (!(await button.isVisible().catch(() => false)) || !(await button.isEnabled().catch(() => false))) continue
    // Earlier presses can have made this one the chosen control; the state counts when it is pressed, not when the page opened.
    const chosen = await button.evaluate((el) => ['aria-selected', 'aria-pressed', 'aria-checked', 'aria-current'].some((a) => ['true', 'page', 'step'].includes(el.getAttribute(a) ?? ''))).catch(() => false)
    if (chosen) continue

    const before = await page.evaluate(() => {
      const w = window as unknown as { __m?: number }
      w.__m = 0
      new MutationObserver((list) => { w.__m = (w.__m ?? 0) + list.length }).observe(document.body, { subtree: true, childList: true, attributes: true, characterData: true })
      return location.href
    })
    let requests = 0
    const count = () => { requests += 1 }
    page.on('request', count)
    await button.click({ timeout: 2500, noWaitAfter: true }).catch(() => undefined)
    await page.waitForTimeout(700)
    page.off('request', count)
    const after = await page.evaluate(() => ({ href: location.href, mutations: (window as unknown as { __m?: number }).__m ?? 0 }))
    if (after.href === before && after.mutations === 0 && requests === 0) dead.push(`${route} -> «${text}» (#${i})`)
    await page.keyboard.press('Escape').catch(() => undefined)
    if (after.href !== before) await page.goto(route)
  }

  return dead
}

test.describe('no control on these screens does nothing', () => {
  test.beforeAll(() => {
    if (!process.env.E2E_SKIP_RESET) resetFixtures()
  })

  for (const route of ROUTES) {
    test(`${route}`, async ({ page }) => {
      test.setTimeout(180_000)
      await authenticateAs(page, ALPHA.admin.email)
      expect(await probe(page, route), 'controls that did nothing').toEqual([])
    })
  }
})
