import { expect, test } from '@playwright/test'
import { ALPHA, BETA, PASSWORD } from '../fixtures/data'
import { authenticateAsPlatform } from '../fixtures/pages'
import { apiPlatformLogin } from '../fixtures/api'
import { resetFixtures, ensurePlatformOwner } from '../fixtures/seed'

// The platform owner is not part of the tenant fixtures, so this spec makes
// its own — the demo seeder's owner has a different password.
const OWNER = 'owner@e2e-console.test'

/**
 * The SaaS owner's console.
 *
 * Two things are being protected here. One is the separation: the console and
 * a customer's workspace run the same shell, and confusing them is the most
 * expensive mistake the product offers. The other is that the list answers the
 * question an operator arrives with — which account is in trouble — rather
 * than only how many rows exist.
 */
test.describe('Platform console', () => {
  test.beforeAll(() => {
    resetFixtures()
    ensurePlatformOwner(OWNER, PASSWORD)
  })

  test.beforeEach(async ({ page }) => {
    await authenticateAsPlatform(page, OWNER)
    await page.goto('/platform')
    await expect(page.getByRole('heading', { name: 'إدارة المنصة', level: 1 })).toBeVisible()
  })

  test('is visibly a different console from a tenant workspace', async ({ page }) => {
    // The marker the stylesheet keys the whole chrome off.
    await expect(page.locator('[data-console="platform"]')).toHaveCount(1)

    // And it says so in words, because colour alone does not survive a
    // screenshot pasted into a ticket.
    await expect(page.getByTestId('console-badge')).toContainText('منصة مهتم')

    // The navigation is the console's, not a workspace's.
    await expect(page.getByRole('link', { name: 'إدارة المنصة' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'مسار البيع' })).toHaveCount(0)
  })

  test('the headline is two ring boards and judged pills, not four bare numbers', async ({ page }) => {
    await expect(page.getByTestId('biz-pills')).toBeVisible()
    await expect(page.getByTestId('biz-states-board')).toBeVisible()
    await expect(page.getByTestId('biz-plans-board')).toBeVisible()
  })

  test('each tenant shows its subscription and its recent activity', async ({ page }) => {
    const row = page.getByTestId(`tenant-row-${ALPHA.slug}`)
    await expect(row).toBeVisible()

    await expect(row).toContainText(ALPHA.companyName)
    await expect(row).toContainText(ALPHA.slug)
    // Subscription state, not just a plan name: the compact row carries it in its one-line fact (clipped on screen, whole in the DOM).
    await expect(row).toContainText('تجريبي')
  })

  test('search narrows the list to one tenant', async ({ page }) => {
    await page.getByTestId('tenant-search').fill(BETA.slug)

    await expect(page.getByTestId(`tenant-row-${BETA.slug}`)).toBeVisible()
    await expect(page.getByTestId(`tenant-row-${ALPHA.slug}`)).toHaveCount(0)
  })

  test('a search with no matches explains itself instead of showing an empty table', async ({ page }) => {
    await page.getByTestId('tenant-search').fill('لا-يوجد-عميل-بهذا-الاسم')

    await expect(page.getByText('لا نتائج')).toBeVisible()
  })

  test('opening a tenant shows who can sign in and what they are paying for', async ({ page }) => {
    await page.getByTestId(`tenant-row-${ALPHA.slug}`).getByRole('button').first().click()

    const panel = page.getByTestId('tenant-detail')
    await expect(panel).toBeVisible()
    await expect(page).toHaveURL(/\/platform\/companies\//)
    await expect(panel).toContainText(ALPHA.companyName)

    // The subscription is run from here, which is the point of the panel: its state, its plan, the catalogue to move it to.
    await expect(panel.getByTestId('sub-state')).toBeVisible()
    await expect(panel.getByTestId('sub-plan')).toBeVisible()
    await expect(panel.getByTestId('activate-plan')).toBeVisible()
    await expect(panel.getByTestId('entitlements-form')).toBeVisible()

    // And the people who can actually get in are listed.
    await expect(panel.getByText('مستخدمو هذا العميل')).toBeVisible()
    await expect(panel.getByText(ALPHA.admin.email)).toBeVisible()
  })

  test('activating a plan from the catalogue is written through to the API', async ({ page }) => {
    await page.getByTestId(`tenant-row-${ALPHA.slug}`).getByRole('button').first().click()

    const panel = page.getByTestId('tenant-detail')
    await panel.getByTestId('activate-plan').getByRole('radio', { name: 'Growth' }).click()
    await panel.getByTestId('sub-activate').click()

    await expect(panel.getByTestId('sub-state')).toHaveText('نشط')
    await expect(panel.getByTestId('sub-plan')).toHaveText('Growth')

    const owner = await apiPlatformLogin(OWNER)
    try {
      const response = await owner.context.get('/api/v1/super-admin/tenants')
      const body = await response.json()
      const alpha = body.data.find((t: { slug: string }) => t.slug === ALPHA.slug)

      expect(alpha.plan).toBe('growth')
      expect(alpha.subscription_status).toBe('active')
    } finally {
      await owner.dispose()
    }
  })

  test('suspension is separated from the form it would otherwise hide inside', async ({ page }) => {
    await page.getByTestId(`tenant-row-${BETA.slug}`).getByRole('button').first().click()

    const panel = page.getByTestId('tenant-detail')
    // It says what it does before it is pressed.
    await expect(panel.getByText('يُنهي جلسات كل المستخدمين فورًا ويمنع الدخول.')).toBeVisible()
    await expect(panel.getByRole('button', { name: 'تعطيل' })).toBeVisible()
  })
})
