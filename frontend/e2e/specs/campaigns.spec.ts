import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs, openReportTab } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'
import { openChannel } from '../fixtures/integrations'

/** The leads already carry campaigns; the hourly job turns them into rows. */
function attributeCampaigns() {
  const backend = process.env.E2E_BACKEND_DIR ?? '../backend'
  execFileSync('php', ['artisan', 'leadflow:sync-campaigns', '--tenant=e2e-alpha'], { cwd: backend, stdio: 'ignore' })
}

test.describe('الحملات — the campaign command center', () => {
  test.beforeAll(() => {
    resetFixtures()
    attributeCampaigns()
  })

  test.afterAll(() => resetFixtures())

  test.beforeEach(async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
  })

  test('opens with the numbers, the funnel from form to deal, and campaigns as cards', async ({ page }) => {
    await page.goto('/campaigns')

    for (const id of ['ck-spend', 'ck-leads', 'ck-qualified', 'ck-cpl', 'ck-cpql', 'ck-roas', 'campaign-funnel', 'campaign-ranking']) {
      await expect(page.getByTestId(id)).toBeVisible()
    }

    // No ad account is connected here, so there is no spend — and the screen says so
    // rather than drawing zeros.
    await expect(page.getByTestId('ck-spend')).toHaveText('—')

    expect(await page.getByTestId('campaign-card').count()).toBeGreaterThan(0)
  })

  test('says which platforms are wired, and never calls an unconnected one connected', async ({ page }) => {
    await page.goto('/campaigns')

    // Every platform has an adapter now; none is connected in this workspace.
    for (const key of ['meta', 'tiktok', 'google_ads', 'snapchat', 'x', 'linkedin']) {
      await expect(page.getByTestId(`platform-${key}`)).toHaveAttribute('data-state', 'available')
    }
  })

  test('integrations show each ad platform as a compact row with its state, or in the one waiting strip', async ({ page }) => {
    await page.goto('/integrations')

    for (const key of ['meta', 'tiktok', 'google_ads', 'snapchat', 'x', 'linkedin']) {
      // A platform is a compact row, or is counted in the one strip of platforms waiting for the owner's keys.
      const row = page.getByTestId(`integration-tile-${key}`)
      if (await row.count()) await expect(row.locator('[data-tone]').first()).toBeVisible()
      else await expect(page.getByTestId('waiting-owner')).toBeVisible()
    }

    // The connect drawer asks for exactly what the platform needs. (Saving is
    // not exercised here: it tests the connection against the real platform.)
    await openChannel(page, 'x')
    await expect(page.getByTestId('ad-connection-drawer')).toBeVisible()
  })

  test('a campaign opens into its eleven figures, its quality and its ads', async ({ page }) => {
    await page.goto('/campaigns')
    await page.getByTestId('campaign-card').first().click()

    await expect(page.getByTestId('campaign-detail')).toBeVisible()
    await expect(page.getByTestId('campaign-figures').locator('[data-testid^="cf-"]')).toHaveCount(11)
    // Cost per opportunity joined the board with the one opportunity definition.
    await expect(page.getByTestId('cf-cpo')).toBeVisible()
    await expect(page.getByTestId('campaign-detail-funnel')).toBeVisible()
    await expect(page.getByTestId('campaign-quality-donut')).toBeVisible()
  })

  test('a change is filed for approval, and a campaign the platform does not know cannot be touched', async ({ page }) => {
    await page.goto('/campaigns')
    await page.getByTestId('campaign-card').first().click()

    await page.getByTestId('campaign-budget').click()
    await page.getByTestId('proposal-new-budget').fill('500')
    await page.getByTestId('proposal-reason').fill('اختبار من المتصفح')
    await page.getByTestId('proposal-submit').click()

    // Known only from its leads: the gateway records the advice and refuses to run it.
    const card = page.getByTestId('proposal-card').first()
    await expect(card).toHaveAttribute('data-status', 'blocked')
    await expect(card.getByTestId('proposal-blocks')).toContainText('ليست مربوطة بالمنصة')
    await expect(card.getByTestId('proposal-approve')).toHaveCount(0)

    await card.getByTestId('proposal-reject').click()
    await expect(page.getByTestId('proposal-card').first()).toHaveAttribute('data-status', 'rejected')
  })

  test('client rules are saved and read back', async ({ page }) => {
    await page.goto('/campaigns')
    await page.getByTestId('open-client-rules').click()

    await page.getByTestId('rule-maxChange').fill('15')
    await page.getByTestId('rule-forbidden').fill('مضمون، مجاني')
    await page.getByTestId('rules-save').click()
    await expect(page.getByTestId('client-rules-drawer')).toBeHidden()

    await page.getByTestId('open-client-rules').click()
    await expect(page.getByTestId('rule-maxChange')).toHaveValue('15')
    await expect(page.getByTestId('rule-forbidden')).toHaveValue('مضمون, مجاني')
  })

  test('the agents can be asked to analyse now, and say what they saw', async ({ page }) => {
    await page.goto('/campaigns')
    // The agents share one place with what needs attention and the approvals, one press away.
    await page.getByTestId('tab-agents').click()
    const panel = page.getByTestId('agents-panel')

    for (const key of ['orchestrator', 'analyst', 'campaign']) {
      await expect(panel.getByTestId(`agent-${key}`)).toBeVisible()
    }

    await panel.getByTestId('run-analysis').click()
    // Without spend nothing can be judged, and the panel says so rather than inventing findings.
    await expect(panel).toContainText('لا شيء يستدعي الانتباه')
    await expect(panel.getByTestId('agent-analyst')).not.toContainText('لم يعمل بعد')
  })

  test('reports join marketing and sales, by platform, project and company', async ({ page }) => {
    await page.goto('/reports')
    await openReportTab(page, 'marketing')

    const tab = page.getByTestId('marketing-sales')
    const board = tab.getByTestId('marketing-board')
    await expect(board.locator('[data-testid^="ranked-row-"]').first()).toBeVisible()
    expect(await board.locator('[data-testid^="ranked-row-"]').count()).toBeGreaterThan(1)

    await page.getByTestId('marketing-group').getByRole('tab', { name: 'حسب المشروع' }).click()
    await expect(tab.getByTestId('marketing-board').locator('[data-testid^="ranked-row-"]').first()).toBeVisible()
  })

  test('the reports agent writes a weekly report that says where its numbers came from', async ({ page }) => {
    await page.goto('/reports')
    await openReportTab(page, 'weekly')
    await page.getByTestId('generate-report').click()

    await page.getByTestId('weekly-report-card').first().getByRole('button').click()
    const drawer = page.getByTestId('weekly-report-drawer')
    await expect(drawer.getByTestId('report-notes')).toContainText('الفواتير الرسمية هي المرجع')
  })

  test('a project opens into its own campaigns, priced and qualified', async ({ page }) => {
    await page.goto('/projects')
    await page.locator('a[href^="/projects/"]').first().click()
    await page.getByTestId('tab-campaigns').click()

    const cards = page.getByTestId('project-campaign-cards').getByTestId('campaign-card')
    await expect(cards.first()).toBeVisible()

    // Same campaign, same screen: the card leads into the campaign itself.
    await cards.first().click()
    await expect(page.getByTestId('campaign-detail')).toBeVisible()
  })

  test('the sales-quality report drills from platform to creative', async ({ page }) => {
    await page.goto('/reports')
    await openReportTab(page, 'quality')
    const report = page.getByTestId('quality-report')
    await expect(report.getByTestId('quality-board').locator('[data-testid^="ranked-row-"]').first()).toBeVisible()

    await page.getByTestId('quality-level').getByRole('tab', { name: 'الحملة' }).click()
    await expect(report.getByTestId('quality-board').locator('[data-testid^="ranked-row-"]').first()).toBeVisible()
  })

  test('the ad accounts view says whether results reach each platform', async ({ page }) => {
    await page.goto('/integrations')
    await page.getByTestId('integrations-tabs').getByRole('tab', { name: 'رجوع النتائج للمنصات' }).click()
    for (const key of ['meta', 'tiktok', 'google_ads', 'snapchat', 'linkedin', 'x']) {
      await expect(page.getByTestId(`conversion-${key}`)).toBeVisible()
    }
  })

  test('a sales rep is not offered campaigns at all', async ({ page }) => {
    await signInAs(page, ALPHA.rep1.email)
    await page.goto('/dashboard')
    await expect(page.locator('a[href="/campaigns"]')).toHaveCount(0)
  })
})
