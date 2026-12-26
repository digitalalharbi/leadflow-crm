import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPlatformLogin } from '../fixtures/api'
import { choose } from '../fixtures/choose'
import { PASSWORD } from '../fixtures/data'
import { signInPlatform } from '../fixtures/pages'
import { ensurePlatformOwner, linkFromEmail, resetFixtures } from '../fixtures/seed'

/**
 * The platform owner's whole journey on an isolated test workspace (never a real client):
 * create a general-activity company, its owner sets a password, the first-run list and the hidden fields follow the
 * activity (no real-estate step, no property fields), and the owner looks in through a read-only support session that
 * both trails record. Fake providers only; nothing is sent.
 */
test.describe('Platform owner journey', () => {
  const slug = 'e2e-owner-journey'
  const adminEmail = 'admin@e2e-owner-journey.test'
  const OWNER = 'owner@e2e.test'

  test.beforeAll(() => {
    resetFixtures()
    ensurePlatformOwner(OWNER, PASSWORD)
  })

  test('create a general company, set it up by activity, look in read-only, and see both audit trails', async ({ page }) => {
    await signInPlatform(page, OWNER)
    await page.getByRole('button', { name: 'عميل جديد' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('اسم الشركة').fill('شركة رحلة المالك')
    await dialog.getByLabel('اسم النظام').fill('رحلة CRM')
    await dialog.getByLabel('النطاق الفرعي').fill(slug)
    await choose(dialog, 'tenant-activity', { key: 'general' })
    await dialog.getByLabel('اسم المدير').fill('مدير الرحلة')
    await dialog.getByLabel('بريد المدير').fill(adminEmail)
    await dialog.getByRole('button', { name: 'إنشاء' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'إغلاق' }).click()

    // The company's admin chooses a password from the emailed link.
    await page.goto(`/set-password/${linkFromEmail(adminEmail, 'set-password')}`)
    await page.getByTestId('new-password').fill(PASSWORD)
    await page.getByTestId('confirm-password').fill(PASSWORD)
    await page.getByTestId('set-password-submit').click()
    // The password exists only once the form has left its page; a title already on screen proves nothing (the next
    // login raced the save and answered 422 on a first run). Same wait as tenant-onboarding.spec.ts.
    await expect(page).not.toHaveURL(/set-password/)
    await expect(page.getByTestId('page-title')).toBeVisible()

    // First-run follows the activity: no units step, and the property fields are hidden from the client.
    const admin = await apiLogin(adminEmail)
    try {
      const steps = await apiGet<{ steps: { key: string }[] }>(admin, '/api/v1/onboarding/checklist')
      expect(steps.steps.map((s) => s.key)).not.toContain('units')
      const me = await apiGet<{ hidden_elements: string[] }>(admin, '/api/v1/auth/me')
      expect(me.hidden_elements).toContain('field.property_type')
    } finally {
      await admin.dispose()
    }

    // The owner looks in read-only (the default) and returns.
    await signInPlatform(page, OWNER)
    await page.getByTestId(`tenant-row-${slug}`).click()
    const panel = page.getByTestId('tenant-detail')
    await panel.getByTestId('support-reason').fill('E2E journey: read-only look')
    await expect(panel.getByTestId('support-readonly')).toHaveAttribute('aria-pressed', 'true')
    await panel.getByTestId('support-enter').click()
    await expect(page.getByTestId('support-banner')).toBeVisible()
    await page.getByTestId('support-stop').click()
    await expect(page).toHaveURL(/\/platform/)

    const owner = await apiPlatformLogin(OWNER)
    try {
      const log = (await (await owner.context.get('/api/v1/super-admin/audit?action=impersonation')).json()).data as { action: string }[]
      expect(log.map((r) => r.action)).toEqual(expect.arrayContaining(['impersonation.started', 'impersonation.ended']))
    } finally {
      await owner.dispose()
    }
  })
})
