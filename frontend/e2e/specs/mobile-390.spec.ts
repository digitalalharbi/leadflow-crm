import { expect, test, type Page } from '@playwright/test'
import { apiGet, apiLogin } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * Every signed-in screen at 390px, the width of the phone most of this product's users hold.
 *
 * mobile.spec.ts already proves that the pages do not scroll sideways at 412px. This sweep asks the
 * questions that one cannot: is anything drawn past the edge, is a control's own label cut off, did a
 * native list come back where a choice belongs, is a label too long for a button, and is the wording
 * still the everyday Saudi it is meant to be. It also opens every tab of every screen, because a tab
 * is where the wide table or the long row hides.
 */
const WIDTH = 390

/** The turns of phrase the interface keeps drifting back to (the same list `glossary.test.ts` holds for the dictionary). */
const FORMAL = ['لا توجد', 'لا يوجد', 'ماذا', 'لماذا', 'يرجى', 'الرجاء', 'سوف ', ' قم ب', 'ليس لديك', 'لم يتم']

/** What the sweep looks at, inside the page, so a finding names the element and not a guess about it. */
async function audit(page: Page): Promise<string[]> {
  return page.evaluate(({ width, formal }) => {
    const found: string[] = []
    const name = (el: Element) => {
      const text = (el.textContent ?? '').replace(/\s+/g, ' ').trim().slice(0, 40)
      const testId = el.getAttribute('data-testid')

      return `${el.tagName.toLowerCase()}${testId ? `[${testId}]` : ''}${text ? ` «${text}»` : ''}`
    }
    const shown = (el: Element) => {
      const box = el.getBoundingClientRect()
      const style = getComputedStyle(el)

      return box.width > 0 && box.height > 0 && style.visibility !== 'hidden' && style.display !== 'none' && Number(style.opacity) > 0
    }
    // Something a parent clips or scrolls is not drawn past the edge: it is cut by design.
    const clipped = (el: Element) => {
      for (let node = el.parentElement; node && node !== document.body; node = node.parentElement) {
        const style = getComputedStyle(node)
        if (style.overflowX !== 'visible' || style.position === 'fixed') return true
      }

      return false
    }

    const root = document.getElementById('root') ?? document.body

    if (document.documentElement.scrollWidth > document.documentElement.clientWidth + 1) {
      found.push(`page scrolls sideways (${document.documentElement.scrollWidth} > ${document.documentElement.clientWidth})`)
    }

    const all = Array.from(root.querySelectorAll<HTMLElement>('*')).filter(shown)

    // 1. Drawn past the edge of the screen.
    for (const el of all) {
      const box = el.getBoundingClientRect()
      if ((box.right > width + 1 || box.left < -1) && !clipped(el) && getComputedStyle(el).position !== 'fixed') {
        found.push(`past the edge (${Math.round(box.left)}..${Math.round(box.right)}): ${name(el)}`)
      }
    }

    // 2. Something to swipe sideways inside the page.
    for (const el of all) {
      const style = getComputedStyle(el)
      if ((style.overflowX === 'auto' || style.overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 2) {
        found.push(`swipes sideways: ${name(el)}`)
      }
    }

    // 3. A control whose own label is cut off with no ellipsis to say so.
    const controls = 'button, a, [role="tab"], [role="button"], label, summary, .chip, [data-chip]'
    for (const el of all.filter((node) => node.matches(controls))) {
      const style = getComputedStyle(el)
      const label = (el.textContent ?? '').trim()
      // The skip link and a swatch's "+" are clipped on purpose: neither is a label a person reads.
      if (label.length > 2 && el.clientWidth > 4 && el.scrollWidth > el.clientWidth + 1 && style.overflowX !== 'visible' && style.textOverflow !== 'ellipsis' && !el.querySelector('.truncate, [class*="truncate"]')) {
        found.push(`label cut off: ${name(el)}`)
      }
    }

    // 4. A native list where a choice belongs.
    for (const el of all.filter((node) => node.tagName === 'SELECT')) found.push(`native select: ${name(el)}`)
    for (const el of all.filter((node) => node.getAttribute('role') === 'combobox' && node.tagName !== 'INPUT')) found.push(`dropdown: ${name(el)}`)

    // 5. A label too long for a thumb-sized control.
    for (const el of all.filter((node) => node.matches('button, [role="tab"], .chip, [data-chip]'))) {
      const label = (el.textContent ?? '').replace(/\s+/g, ' ').trim()
      if (label.length > 32 && el.getBoundingClientRect().height < 64 && !el.querySelector('.truncate, [class*="truncate"]') && getComputedStyle(el).textOverflow !== 'ellipsis') {
        found.push(`label too long (${label.length}): ${name(el)}`)
      }
    }

    // 6. Wording: a key that was never translated, or the formal turns of phrase the product avoids.
    const text = (root as HTMLElement).innerText
    for (const word of formal) if (text.includes(word)) found.push(`formal wording: «${word.trim()}»`)
    for (const key of text.match(/\b[a-z][a-zA-Z0-9]*(?:\.[a-zA-Z0-9_]+){2,}\b/g) ?? []) {
      if (!/\.(com|sa|io|net|org|pro|test|png|jpg|pdf|csv|xlsx)$/.test(key) && !/^\d/.test(key)) found.push(`raw translation key: ${key}`)
    }
    if (/\b(undefined|NaN|null)\b/.test(text)) found.push('«undefined / NaN / null» is on screen')

    return Array.from(new Set(found))
  }, { width: WIDTH, formal: FORMAL })
}

async function settled(page: Page) {
  await expect(page.getByTestId('page-title').or(page.getByRole('heading', { level: 1 })).first()).toBeVisible()
  await page.waitForLoadState('networkidle').catch(() => {})
}

test.describe('Every signed-in screen at 390px', () => {
  test.use({ viewport: { width: WIDTH, height: 844 } })

  let leadId = ''
  let campaignId = ''
  let projectId = ''

  test.beforeAll(async () => {
    resetFixtures()
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      const leads = await apiGet<{ id: string }[] | { leads?: { id: string }[] }>(admin, '/api/v1/leads?per_page=1')
      leadId = (Array.isArray(leads) ? leads : (leads.leads ?? []))[0]?.id ?? ''
      const projects = await apiGet<{ id: string }[] | { projects: { id: string }[] }>(admin, '/api/v1/projects')
      projectId = (Array.isArray(projects) ? projects : projects.projects)[0]?.id ?? ''
      const campaigns = await admin.context.get('/api/v1/campaigns')
      if (campaigns.ok()) {
        const body = (await campaigns.json()) as { data: { id: string }[] | { campaigns?: { id: string }[] } }
        campaignId = (Array.isArray(body.data) ? body.data : (body.data.campaigns ?? []))[0]?.id ?? ''
      }
    } finally {
      await admin.dispose()
    }
  })

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
  })

  const STATIC = [
    '/dashboard', '/my-day', '/work', '/inbox', '/tasks', '/leads', '/pipeline', '/follow-ups', '/visits', '/campaigns', '/creatives',
    '/tracking', '/partners', '/agents', '/companies', '/projects', '/automation', '/emails', '/journey', '/reports',
    '/audit', '/integrations', '/users', '/access', '/settings', '/settings/profile', '/data-quality', '/readiness',
    '/welcome', '/notifications',
  ]

  for (const path of STATIC) {
    test(`${path}: nothing past the edge, no cut-off label, no native list, plain wording; every tab too`, async ({ page }) => {
      await page.goto(path)
      await settled(page)

      const problems: string[] = (await audit(page)).map((line) => `${path}: ${line}`)

      // Every tab on the screen, opened: the wide table or the long row is usually on the second one.
      const tabs = page.locator('main [role="tablist"]:visible [role="tab"]:visible')
      const count = Math.min(await tabs.count(), 12)
      for (let index = 0; index < count; index++) {
        const tab = tabs.nth(index)
        const label = ((await tab.textContent()) ?? '').trim().slice(0, 30)
        await tab.scrollIntoViewIfNeeded().catch(() => {})
        await tab.click({ timeout: 5000 }).catch(() => {})
        await page.waitForLoadState('networkidle').catch(() => {})
        problems.push(...(await audit(page)).map((line) => `${path} › ${label}: ${line}`))
      }

      expect(Array.from(new Set(problems)), `${path} does not fit a 390px phone`).toEqual([])
    })
  }

  test('a lead, a campaign, a project and a form open without breaking the width', async ({ page }) => {
    const problems: string[] = []
    const paths = [
      leadId && `/leads/${leadId}`,
      campaignId && `/campaigns/${campaignId}`,
      projectId && `/projects/${projectId}`,
    ].filter(Boolean) as string[]

    expect(paths.length, 'the fixtures give a lead and a project to open').toBeGreaterThanOrEqual(2)

    for (const path of paths) {
      await page.goto(path)
      await settled(page)
      problems.push(...(await audit(page)).map((line) => `${path.replace(/[0-9a-f-]{36}/, ':id')}: ${line}`))

      const tabs = page.locator('main [role="tablist"]:visible [role="tab"]:visible')
      const count = Math.min(await tabs.count(), 12)
      for (let index = 0; index < count; index++) {
        const tab = tabs.nth(index)
        const label = ((await tab.textContent()) ?? '').trim().slice(0, 30)
        await tab.scrollIntoViewIfNeeded().catch(() => {})
        await tab.click({ timeout: 5000 }).catch(() => {})
        await page.waitForLoadState('networkidle').catch(() => {})
        problems.push(...(await audit(page)).map((line) => `${path.replace(/[0-9a-f-]{36}/, ':id')} › ${label}: ${line}`))
      }
    }

    expect(Array.from(new Set(problems))).toEqual([])
  })

  test('the sheets and dialogs a phone opens fit too: More, notifications, the new-lead form', async ({ page }) => {
    const problems: string[] = []

    await page.getByTestId('bottom-nav-more').click()
    await expect(page.getByTestId('more-menu')).toBeVisible()
    await page.waitForTimeout(400)
    problems.push(...(await audit(page)).map((line) => `More: ${line}`))
    await page.getByTestId('more-close').click()

    await page.getByTestId('notifications-toggle').click()
    await expect(page.getByTestId('notification-center')).toBeVisible()
    problems.push(...(await audit(page)).map((line) => `notifications: ${line}`))
    await page.getByTestId('notifications-close').click()

    await page.getByTestId('bottom-nav-add').click()
    await expect(page.getByRole('dialog')).toBeVisible()
    await page.waitForTimeout(400)
    problems.push(...(await audit(page)).map((line) => `new lead: ${line}`))

    expect(Array.from(new Set(problems))).toEqual([])
  })
})
