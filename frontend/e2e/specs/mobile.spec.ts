import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost } from '../fixtures/api'
import { ALPHA, LEADS } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The phone layout, which is where a sales rep actually works.
 *
 * Only the screens a rep uses between visits are covered here; re-running the
 * whole suite at a second viewport would cost minutes to catch the same bugs.
 */
test.describe('Mobile layout', () => {
  test.beforeAll(() => resetFixtures())

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
  })

  test('the report date range stays inside its card on the narrowest phone', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 844 })
    await page.goto('/reports?tab=marketing')
    await expect(page.getByTestId('report-filters')).toBeVisible()
    // On a phone the custom dates open from the filters button.
    if (await page.getByTestId('report-filters-toggle').isVisible()) await page.getByTestId('report-filters-toggle').click()

    const card = await page.getByTestId('report-filters').boundingBox()
    for (const id of ['report-date-from', 'report-date-to']) {
      const box = await page.getByTestId(id).boundingBox()
      expect(box && card && box.x >= card.x - 1 && box.x + box.width <= card.x + card.width + 1, `${id} sits inside the filter card`).toBe(true)
    }
  })

  test('the dashboard fits the screen with no sideways scrolling', async ({ page }) => {
    await expect(page.getByTestId('dashboard-board')).toBeVisible()

    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    )
    expect(overflow).toBeLessThanOrEqual(1)
  })

  test('More is a sheet that rises from the bottom: cards to tap, closed by its button, its backdrop and Escape', async ({ page }) => {
    const nav = page.getByRole('link', { name: 'العملاء المحتملون' })
    await expect(nav).not.toBeInViewport()

    // "More" on the tab bar opens the sheet, the way an app's last tab does.
    await page.getByTestId('bottom-nav-more').click()
    await expect(nav).toBeInViewport()
    const menu = page.getByTestId('more-menu')
    // It rises from the bottom and has a gap above it: never a panel pushed in from a side edge. Measured once it has
    // settled: during the rise its edge is still below the screen.
    await expect.poll(async () => {
      const b = (await menu.boundingBox())!
      return Math.round(b.y + b.height)
    }).toBe(page.viewportSize()!.height)
    const box = (await menu.boundingBox())!
    expect(box.x).toBeLessThanOrEqual(1)
    expect(box.y).toBeGreaterThan(4)

    await page.getByTestId('more-close').click()
    await expect(menu).toBeHidden()

    await page.getByTestId('bottom-nav-more').click()
    await expect(menu).toBeVisible()
    await page.getByTestId('more-scrim').click({ position: { x: 10, y: 6 } })
    await expect(menu).toBeHidden()

    await page.getByTestId('bottom-nav-more').click()
    await expect(menu).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(menu).toBeHidden()

    // Choosing a destination goes there and closes the sheet rather than leaving it over the page.
    await page.getByTestId('bottom-nav-more').click()
    await nav.click()
    await expect(page).toHaveURL(/\/leads/)
    await expect(menu).toBeHidden()
    await expect(page.getByRole('heading', { name: 'العملاء المحتملون', level: 1 })).toBeVisible()
  })

  test('the look can be changed from More, and it sticks', async ({ page }) => {
    await page.getByTestId('bottom-nav-more').click()
    await page.getByTestId('appearance-dark').click()
    await expect(page.locator('html')).toHaveClass(/dark/)
    await expect(page.getByTestId('appearance-dark')).toHaveAttribute('aria-pressed', 'true')
    await page.getByTestId('appearance-light').click()
    await expect(page.locator('html')).not.toHaveClass(/dark/)
  })

  test('the centre action puts a lead in from anywhere, including the leads page itself', async ({ page }) => {
    const add = page.getByTestId('bottom-nav-add')
    await expect(add).toBeVisible()
    // Big enough for a thumb.
    const box = (await add.boundingBox())!
    expect(box.width).toBeGreaterThanOrEqual(48)

    await add.click()
    await expect(page).toHaveURL(/\/leads/)
    await expect(page.getByRole('dialog')).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog')).toBeHidden()

    // Already on the page: the same tap opens the form again.
    await add.click()
    await expect(page.getByRole('dialog')).toBeVisible()
  })

  test('the pipeline shows one stage at a time, chosen from a row that wraps, with nothing to swipe', async ({ page }) => {
    await page.goto('/pipeline')
    const tabs = page.getByTestId('pipeline-stage-tabs')
    await expect(tabs).toBeVisible()

    const columns = page.locator('[data-testid^="pipeline-column-"]')
    await expect(columns.locator('visible=true')).toHaveCount(1)

    const second = tabs.getByRole('tab').nth(1)
    await second.click()
    await expect(second).toHaveAttribute('aria-selected', 'true')
    await expect(columns.locator('visible=true')).toHaveCount(1)
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1)
  })

  test('it has a tab bar at the thumb, like an app, and the header is a flat bar', async ({ page }) => {
    const bar = page.getByTestId('bottom-nav')
    await expect(bar).toBeVisible()

    // Three places, the centre action and "More"; the current one is marked.
    await expect(bar.getByRole('link')).toHaveCount(3)
    await expect(bar.getByTestId('bottom-nav-add')).toBeVisible()
    await expect(bar.getByTestId('bottom-tab-home')).toHaveClass(/bottom-tab-active/)
    // A manager's day: dashboard, work now, projects; reports and the rest are cards in More.
    await bar.getByTestId('bottom-tab-projects').click()
    await expect(page).toHaveURL(/\/projects/)
    await expect(bar.getByTestId('bottom-tab-projects')).toHaveClass(/bottom-tab-active/)
    await page.goto('/leads')

    // Pinned to the bottom edge, and tall enough for a thumb.
    const box = (await bar.boundingBox())!
    const viewport = page.viewportSize()!
    expect(Math.abs(box.y + box.height - viewport.height)).toBeLessThanOrEqual(1)
    expect(box.height).toBeGreaterThanOrEqual(56)

    // The header is a bar across the top, not a floating capsule, and has no menu button of its own.
    const header = (await page.getByTestId('app-header').boundingBox())!
    expect(header.x).toBeLessThanOrEqual(1)
    expect(Math.round(header.width)).toBe(viewport.width)
    expect(header.y).toBeLessThanOrEqual(1)

    // The last thing on a long page is not hidden behind the bar.
    await expect(page.getByTestId('lead-row').first()).toBeVisible()
    await expect.poll(async () => {
      await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight))

      return page.evaluate(() => document.querySelector('main')!.getBoundingClientRect().bottom)
    }).toBeLessThanOrEqual(box.y + 1)
  })

  test('typing hides the tab bar so it does not sit on the keyboard', async ({ page }) => {
    await page.goto('/leads')
    await expect(page.getByTestId('bottom-nav')).toBeVisible()
    await page.getByTestId('lead-search').focus()
    await expect(page.getByTestId('bottom-nav')).toHaveCount(0)
    await page.getByTestId('lead-search').blur()
    await expect(page.getByTestId('bottom-nav')).toBeVisible()
  })

  test('the leads list shows stage and interest without horizontal scrolling', async ({ page }) => {
    await page.goto('/leads')
    // On a phone the list is cards by default: status, temperature and the actions sit in the card itself.
    await expect(page.getByTestId('lead-row').first()).toBeVisible()

    // Status and temperature are on the card, so the two things
    // a rep scans for are visible without swiping anything.
    const firstRow = page.getByTestId('lead-row').first()
    await expect(firstRow.getByText(/جديد|تم التواصل|مؤهل|موعد|تم البيع|فرصة خاسرة/).first()).toBeVisible()

    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    )
    expect(overflow).toBeLessThanOrEqual(1)
  })

  test('a lead can be worked from the phone', async ({ page }) => {
    await page.goto('/leads')
    // Click only once the list has re-rendered for the search: a link replaced mid-click navigates nowhere.
    const searched = page.waitForResponse((r) => r.url().includes('/api/v1/leads') && r.url().includes('search=') && r.ok())
    await page.getByTestId('lead-search').fill(LEADS.activity)
    await searched
    // The page scrolls smoothly: bring the row fully into view and let the scroll finish before the tap, or the tap
    // is aimed at where the row was mid-glide.
    const row = page.getByRole('link', { name: LEADS.activity })
    await expect(row).toHaveCount(1)
    // Centred, not merely inside the viewport: a row at the very bottom edge sits behind the fixed tab bar, and the tap
    // lands on the bar (seen in CI at y=825 of 839) and opens nothing.
    await row.evaluate((el) => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
    await expect(row).toBeInViewport({ ratio: 1 })
    // The figures above the list are re-read for the search and arrive after the rows: when they land the row moves,
    // and a tap aimed at where it was opens nothing. Wait until it has stopped moving.
    await expect.poll(async () => {
      const first = await row.boundingBox()
      await page.waitForTimeout(250)
      const second = await row.boundingBox()

      return first !== null && first.y === second?.y
    }).toBe(true)
    await row.evaluate((el) => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
    await row.click()

    // The phone's own lead screen: the four ways to reach them at the top, the same four in a bar that
    // stays at the bottom — none of it needs scrolling into the page body.
    await expect(page.getByTestId('mobile-lead')).toBeVisible()
    await expect(page.getByTestId('quick-call')).toBeInViewport()
    await expect(page.getByTestId('quick-whatsapp')).toBeVisible()
    await expect(page.getByTestId('quick-message')).toBeVisible()
    await expect(page.getByTestId('sales-bar')).toBeInViewport()
    await expect(page.getByTestId('sales-outcome')).toBeVisible()
  })

  /**
   * The screens an admin opens, swept for sideways scroll.
   *
   * The rep's screens above are checked one by one because each has something
   * specific to assert. These have one thing in common and it is the one that
   * breaks: a grid item's automatic minimum size is its min-content width, so a
   * single card holding something that does not wrap — a webhook URL — sized
   * the column to 689px inside a 343px screen and pushed the whole integrations
   * page off to the side. The `truncate` on it could not help, because the
   * column had already been sized to fit it.
   *
   * Cheap: a handful of navigations, not a second run of the suite.
   */
  for (const path of [
    '/dashboard', '/work', '/leads', '/pipeline', '/follow-ups', '/visits', '/campaigns', '/creatives', '/tracking', '/partners',
    '/agents', '/companies', '/projects', '/automation', '/journey', '/reports', '/insights', '/audit', '/integrations', '/users',
    '/access', '/settings', '/settings/profile', '/security', '/data-quality', '/readiness', '/welcome',
  ]) {
    test(`${path} fits the screen: the page does not scroll sideways, and nothing in it needs a sideways swipe`, async ({ page }) => {
      await page.goto(path)
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
      await page.waitForLoadState('networkidle').catch(() => {})

      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      )
      expect(overflow, `${path} scrolls sideways on a phone`).toBeLessThanOrEqual(1)

      // A strip of tabs, a table or a matrix that scrolls inside itself is the same sideways swipe by another name.
      const swipes = await page.evaluate(() => Array.from(document.querySelectorAll<HTMLElement>('main *')).filter((el) => {
        const box = el.getBoundingClientRect()
        const style = getComputedStyle(el)
        return box.width > 0 && box.height > 0 && style.visibility !== 'hidden'
          && (style.overflowX === 'auto' || style.overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 2
      }).map((el) => `${el.tagName.toLowerCase()}.${(el.className?.toString() ?? '').split(' ').slice(0, 4).join('.')}`))
      expect(swipes, `${path} has something to swipe sideways`).toEqual([])
    })
  }

  test('the follow-ups page is usable on a phone', async ({ page }) => {
    await page.goto('/follow-ups?bucket=overdue')

    await expect(page.locator('ul > li').first()).toBeVisible()
    await expect(page.locator('ul > li').first().getByRole('button', { name: 'إتمام' })).toBeVisible()

    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    )
    expect(overflow).toBeLessThanOrEqual(1)
  })

  test('More lays the places out as cards for a thumb, with who you are and signing out', async ({ page }) => {
    await page.getByTestId('bottom-nav-more').click()
    const menu = page.getByTestId('more-menu')
    await expect(menu).toBeInViewport()

    const box = (await menu.boundingBox())!
    expect(Math.round(box.width)).toBe(page.viewportSize()!.width)
    await expect(page.getByTestId('more-identity')).toBeVisible()
    await expect(page.getByTestId('more-appearance')).toBeVisible()
    await expect(page.getByTestId('more-logout')).toBeAttached()

    // Every place is a card or a row, each one big enough to hit, and none needs a sideways swipe to reach.
    const links = await menu.getByRole('navigation').getByRole('link').all()
    expect(links.length).toBeGreaterThan(3)
    for (const row of links) {
      const height = (await row.boundingBox())?.height
      if (height) expect(height).toBeGreaterThanOrEqual(44)
    }
    await expect(menu.getByTestId('more-card-leads')).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1)
  })

  test('notifications open as a whole screen, and close again', async ({ page }) => {
    await page.getByTestId('notifications-toggle').click()
    const center = page.getByTestId('notification-center')
    await expect(center).toBeVisible()
    expect(Math.round((await center.boundingBox())!.width)).toBe(page.viewportSize()!.width)
    await page.getByTestId('notifications-close').click()
    await expect(center).toHaveCount(0)
  })

  test('a landing page is managed from a phone: status, link, text; the layout waits for a larger screen', async ({ page }) => {
    const admin = await apiLogin(ALPHA.admin.email)
    const projects = await apiGet<{ id: string }[] | { projects: { id: string }[] }>(admin, '/api/v1/projects')
    const projectId = (Array.isArray(projects) ? projects : projects.projects)[0].id
    const slug = `phone-${Date.now()}`
    const made = await apiPost(admin, '/api/v1/tracking/forms', {
      name: 'صفحة الهاتف', project_id: projectId, template: 'real_estate_interest', slug, consent_required: false, headline: 'عنوان',
      page: { template: 'real_estate_lead', tags: [], facts: [], cta: { form: { enabled: true }, whatsapp: { enabled: false }, phone: { enabled: false }, primary: 'form' } },
    })
    expect(made.ok(), await made.text()).toBeTruthy()
    const id = (await made.json()).data.form.id
    const published = await apiPost(admin, `/api/v1/tracking/forms/${id}/publish`)
    expect(published.ok(), await published.text()).toBeTruthy()

    await page.goto('/tracking')
    await page.getByTestId('tracking-tabs').getByRole('tab', { name: 'النماذج' }).click()
    await page.getByTestId(`form-${id}`).scrollIntoViewIfNeeded()
    await expect(page.getByTestId(`copy-form-link-${id}`)).toBeVisible()
    await expect(page.getByTestId(`form-leads-${id}`)).toBeVisible()
    await expect(page.getByTestId(`view-form-${id}`)).toHaveAttribute('href', `/p/${slug}`)

    await page.goto(`/tracking/forms/${id}`)
    await expect(page.getByTestId('builder-phone-note')).toBeVisible()
    await expect(page.getByTestId('add-section')).toBeHidden()
    await expect(page.getByTestId('form-settings-tabs')).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)
  })

  test('fields are thumb-sized on a phone and do not make iOS zoom', async ({ page }) => {
    await page.goto('/leads')
    const field = page.locator('input.field').first()
    await expect(field).toBeVisible()
    const box = await field.evaluate((el) => { const s = getComputedStyle(el); return { height: parseFloat(s.height), font: parseFloat(s.fontSize) } })
    expect(box.height).toBeGreaterThanOrEqual(48)
    expect(box.font).toBeGreaterThanOrEqual(16)
  })
})
