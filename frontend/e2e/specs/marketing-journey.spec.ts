import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost, postWebhook, type ApiSession } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { authenticateAs, openReportTab } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The marketing manager's road, over the real API and in the browser, with fake providers only (the lead-form payloads are
 * posted to the workspace's own webhook; nothing reaches an ad platform and nobody is contacted).
 *
 *   a campaign's leads arrive -> sales works them (one won with a value, one lost with its reason) ->
 *   the campaign's row in the report says exactly that -> the marketing manager sees the campaign on the reports
 *   screen and shares it -> and reads them without seeing who the person is.
 *
 * Numbers are asserted as the difference the journey made, because the shared fixtures already hold leads.
 */
test.describe('رحلة مدير التسويق من الحملة إلى النتيجة', () => {
  test.describe.configure({ mode: 'serial' })

  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  const stamp = String(Date.now()).slice(-6)
  const campaign = `حملة رحلة التسويق ${stamp}`
  const people = [1, 2, 3].map((n) => ({ name: `عميل التسويق ${n} ${stamp}`, mobile: `05${stamp}${n}${n}` }))

  let admin: ApiSession
  let key = ''
  let secret = ''

  const campaignRow = async () => {
    const report = await apiGet<{ rows: Record<string, unknown>[] }>(admin, '/api/v1/reports?type=campaign&per_page=200')

    return report.rows.find((r) => JSON.stringify(r).includes(campaign)) as { total: number; won: number; lost: number } | undefined
  }

  const find = async (name: string) => {
    const list = await apiGet<{ id: string; full_name: string }[]>(admin, `/api/v1/leads?search=${encodeURIComponent(name)}`)

    return list.find((l) => l.full_name === name)!
  }

  test.beforeAll(async () => {
    admin = await apiLogin(ALPHA.admin.email)
    const integrations = await apiGet<{ integrations: Array<{ integration: { id: string } | null; provider: string }> }>(admin, '/api/v1/integrations')
    const hook = integrations.integrations.find((i) => i.provider === 'generic_webhook')!
    const created = await (await apiPost(admin, `/api/v1/integrations/${hook.integration!.id}/webhooks`, { label: 'E2E marketing journey' })).json()
    key = (created.data.endpoint.url as string).split('/webhooks/')[1].split('/')[0]
    secret = created.data.secret as string
  })

  test.afterAll(async () => {
    await admin.dispose()
  })

  test('the campaign sends three leads and sales works them: one won, one lost with a reason', async () => {
    for (const p of people) {
      const res = await postWebhook(key, secret, { name: p.name, mobile: p.mobile, platform: 'fb', campaign_name: campaign, adset_name: 'الرياض', ad_name: 'فيديو', campaign_id: `mj-${stamp}`, ad_id: `mja-${stamp}` })
      expect(res.status()).toBe(200)
    }

    const [won, lost] = [await find(people[0].name), await find(people[1].name)]
    for (const status of ['contacted', 'qualified', 'appointment']) expect((await apiPost(admin, `/api/v1/leads/${won.id}/status`, { status })).ok()).toBe(true)
    expect((await apiPost(admin, `/api/v1/leads/${won.id}/status`, { status: 'won', deal_value: 300000 })).ok()).toBe(true)
    // A loss without its reason is refused; with one it is kept.
    expect((await apiPost(admin, `/api/v1/leads/${lost.id}/status`, { status: 'lost' })).status()).toBe(422)
    const { lost_reasons: reasons } = await apiGet<{ lost_reasons: { id: string }[] }>(admin, '/api/v1/settings')
    expect((await apiPost(admin, `/api/v1/leads/${lost.id}/status`, { status: 'lost', lost_reason_id: reasons[0].id })).ok()).toBe(true)
  })

  test('the campaign row says three leads, one won, one lost', async () => {
    const row = await campaignRow()
    expect(row, 'the campaign has a row in the campaign report').toBeDefined()
    expect(row!.total).toBe(3)
    expect(row!.won).toBe(1)
    expect(row!.lost).toBe(1)
  })

  test('the marketing manager sees the campaign on the reports screen and shares it', async ({ page, browser }) => {
    await authenticateAs(page, ALPHA.marketing.email)
    await page.goto('/reports')
    await openReportTab(page, 'campaigns')
    await expect(page.getByTestId('campaigns-board')).toContainText(campaign)

    const marketing = await apiLogin(ALPHA.marketing.email)
    const anonymous = await browser.newContext()
    try {
      const created = await marketing.context.post('/api/v1/report-shares', { data: { name: `تقرير الحملة ${stamp}`, template: 'marketing', days: 365 } })
      expect(created.ok()).toBe(true)
      const token = ((await created.json()).data.share.url as string).split('/').pop()!
      expect((await anonymous.request.get(`/api/v1/shared/reports/${token}`)).ok()).toBe(true)
      const open = await anonymous.newPage()
      await open.goto(`/reports/share/${token}`)
      await expect(open.locator('body')).not.toContainText('تعذّر')
    } finally {
      await anonymous.close()
      await marketing.dispose()
    }
  })

  test('the marketing manager reads the campaign lead, never the person behind it, and cannot change it', async () => {
    const lead = await find(people[2].name)
    const marketing = await apiLogin(ALPHA.marketing.email)
    try {
      const read = await marketing.context.get(`/api/v1/leads/${lead.id}`)
      expect(read.ok()).toBe(true)
      expect(await read.text()).not.toContain(people[2].mobile.slice(1))
      expect((await read.json()).data.email ?? null).toBeNull()

      const write = await marketing.context.patch(`/api/v1/leads/${lead.id}`, { data: { full_name: 'x' } })
      expect(write.status()).toBe(403)
    } finally {
      await marketing.dispose()
    }
  })
})
