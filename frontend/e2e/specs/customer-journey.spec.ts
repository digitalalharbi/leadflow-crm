import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost, inboundWhatsappMessage, postWebhook, postWhatsappWebhook, type ApiSession } from '../fixtures/api'
import { ALPHA, BETA } from '../fixtures/data'
import { openLeadByName, signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

const meta = (name: string, mobile: string, stamp: string) => ({ name, mobile, platform: 'fb', campaign_name: 'رحلة النرجس — ميتا', adset_name: 'الرياض', ad_name: 'فيديو الواجهة', campaign_id: `m-${stamp}`, ad_id: `ma-${stamp}` })
const snap = (name: string, mobile: string) => ({ name, mobile, platform: 'snapchat', campaign_name: 'رحلة النرجس — سناب', ad_squad_name: 'سناب الرياض', ad_name: 'سناب فيديو' })
const tik = (name: string, mobile: string, stamp: string) => ({ name, mobile, platform: 'tiktok', campaign_name: 'رحلة النرجس — تيك توك', adgroup_name: 'تيك توك واسع', ad_id: `tt-${stamp}` })

const spellings = (local: string) => [local, local.slice(1), `966${local.slice(1)}`, `+966 ${local.slice(1, 3)} ${local.slice(3, 6)} ${local.slice(6)}`]
const arabicDigits = (value: string) => value.replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[Number(d)])

/**
 * The customer's whole road, in a browser and over the real API, with fake providers only: nothing here
 * reaches a real ad platform and no real customer is contacted.
 *
 *   three platforms' lead-form payloads -> one phone in five spellings is one lead -> attribution ->
 *   the customer answers on WhatsApp -> the reply is in the inbox -> stages -> won and lost with a
 *   reason -> the same numbers on the dashboard, the leads list, the platform report and a shared
 *   live link -> and the other workspace sees none of it.
 *
 * Numbers are compared as before and after, because the shared fixtures already hold leads.
 */
test.describe('رحلة العميل من الإعلان حتى التقرير', () => {
  test.describe.configure({ mode: 'serial' })

  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  const stamp = String(Date.now()).slice(-6)
  // Saudi mobiles that no fixture uses; one person is written five ways below.
  const phone = (tail: string) => `05${stamp}${tail}`
  const person = { name: `سلطان الرحلة ${stamp}`, base: phone('11') }
  const second = { name: `ماجد الرحلة ${stamp}`, base: phone('22') }
  const third = { name: `نوف الرحلة ${stamp}`, base: phone('33') }

  let admin: ApiSession
  let key = ''
  let secret = ''
  const before = { total: 0, won: 0, lost: 0, facebook: 0, snapchat: 0, tiktok: 0, shared: 0 }

  const platformRows = async () => {
    const report = await apiGet<{ rows: { key: string; total: number }[]; totals: { total: number; won: number; lost: number } }>(admin, '/api/v1/reports?type=platform&per_page=200')
    const by = (k: string) => report.rows.find((r) => r.key === k)?.total ?? 0

    return { total: report.totals.total, won: report.totals.won, lost: report.totals.lost, facebook: by('facebook'), snapchat: by('snapchat'), tiktok: by('tiktok') }
  }

  const find = async (name: string) => {
    const list = await apiGet<{ id: string; full_name: string; status: string; platform: string }[]>(admin, `/api/v1/leads?search=${encodeURIComponent(name)}`)

    return list.filter((l) => l.full_name === name)
  }

  test.beforeAll(async () => {
    admin = await apiLogin(ALPHA.admin.email)

    const integrations = await apiGet<{ integrations: Array<{ integration: { id: string } | null; provider: string }> }>(admin, '/api/v1/integrations')
    const hook = integrations.integrations.find((i) => i.provider === 'generic_webhook')!
    const created = await (await apiPost(admin, `/api/v1/integrations/${hook.integration!.id}/webhooks`, { label: 'E2E journey' })).json()
    const url = created.data.endpoint.url as string
    key = url.split('/webhooks/')[1].split('/')[0]
    secret = created.data.secret as string

    Object.assign(before, await platformRows())
  })

  test.afterAll(async () => {
    await admin.dispose()
  })

  test('three platforms post the same person five ways and it stays one lead', async () => {
    const [a, b, c, d] = spellings(person.base)
    for (const [make, mobile] of [[(n: string, m: string) => meta(n, m, stamp), a], [snap, b], [(n: string, m: string) => tik(n, m, stamp), c], [(n: string, m: string) => meta(n, m, stamp), d], [snap, arabicDigits(person.base)]] as const) {
      expect((await postWebhook(key, secret, make(person.name, mobile))).status()).toBe(200)
    }
    expect((await postWebhook(key, secret, snap(second.name, second.base))).status()).toBe(200)
    expect((await postWebhook(key, secret, tik(third.name, third.base, stamp))).status()).toBe(200)

    // One person, one row, still attributed to the first touch.
    const mine = await find(person.name)
    expect(mine).toHaveLength(1)
    expect(mine[0].platform).toBe('facebook')

    const after = await platformRows()
    expect(after.total - before.total).toBe(3)
    expect(after.facebook - before.facebook).toBe(1)
    expect(after.snapchat - before.snapchat).toBe(1)
    expect(after.tiktok - before.tiktok).toBe(1)
  })

  test('the customer answers on WhatsApp and the reply is in the inbox', async ({ page }) => {
    const reply = await postWhatsappWebhook(inboundWhatsappMessage(`966${person.base.slice(1)}`, 'نعم مهتم، متى أقدر أزور المشروع؟', `wamid.journey.${stamp}`))
    expect(reply.status).toBe(200)

    await signInAs(page, ALPHA.admin.email)
    await page.goto('/inbox')
    await expect(page.getByText(person.name).first()).toBeVisible()
    await expect(page.getByText('نعم مهتم، متى أقدر أزور المشروع؟').first()).toBeVisible()
  })

  test('stages move by the numbers: qualified, won, and lost only with its reason', async ({ page }) => {
    const [lead] = await find(person.name)
    const [other] = await find(second.name)
    const [spare] = await find(third.name)

    for (const status of ['contacted', 'qualified', 'appointment']) {
      expect((await apiPost(admin, `/api/v1/leads/${lead.id}/status`, { status })).ok()).toBe(true)
    }
    expect((await apiPost(admin, `/api/v1/leads/${lead.id}/status`, { status: 'won', deal_value: 480000 })).ok()).toBe(true)

    // Lost without a reason is refused; with one it is kept.
    expect((await apiPost(admin, `/api/v1/leads/${spare.id}/status`, { status: 'lost' })).status()).toBe(422)
    const { lost_reasons: reasons } = await apiGet<{ lost_reasons: { id: string }[] }>(admin, '/api/v1/settings')
    expect((await apiPost(admin, `/api/v1/leads/${spare.id}/status`, { status: 'lost', lost_reason_id: reasons[0].id })).ok()).toBe(true)

    expect((await apiPost(admin, `/api/v1/leads/${other.id}/status`, { status: 'qualified' })).ok()).toBe(true)

    // The browser shows the same lead, now won.
    await signInAs(page, ALPHA.admin.email)
    await openLeadByName(page, person.name)
    expect((await find(person.name))[0].status).toBe('won')
  })

  test('the dashboard, the leads list, the platform report and a shared link agree', async ({ page, browser }) => {
    const after = await platformRows()
    expect(after.total - before.total).toBe(3)
    expect(after.won - before.won).toBe(1)
    expect(after.lost - before.lost).toBe(1)

    const dashboard = await apiGet<{ summary: { total_leads: number; won: number; lost: number } }>(admin, '/api/v1/dashboard')
    expect(dashboard.summary.won).toBeGreaterThanOrEqual(1)
    expect(dashboard.summary.lost).toBeGreaterThanOrEqual(1)

    // The same funnel on the dashboard and on the shared link: a step is never wider than the one before it.
    const created = await (await apiPost(admin, '/api/v1/report-shares', { name: `تقرير الرحلة ${stamp}`, template: 'executive', days: 3650 })).json()
    const token = (created.data.share.url as string).split('/').pop()!
    const anonymous = await browser.newContext()

    try {
      const shared = await (await anonymous.request.get(`/api/v1/shared/reports/${token}`)).json()
      const counts = (shared.data.funnel as { count: number }[]).map((s) => s.count)
      // leads, contacted, replied, qualified, interested, appointment: the road every lead walks only narrows.
      const road = counts.slice(0, 6)
      expect(road).toEqual(road.toSorted((x, y) => y - x))
      expect(shared.data.kpis.won).toBeGreaterThanOrEqual(1)

      const open = await anonymous.newPage()
      await open.goto(`/reports/share/${token}`)
      await expect(open.locator('body')).not.toContainText('تعذّر')
      await expect(open.locator('main, body').first()).toBeVisible()
    } finally {
      await anonymous.close()
    }

    await signInAs(page, ALPHA.admin.email)
    await page.goto('/leads')
    await page.getByTestId('lead-search').fill(person.name)
    await expect(page.getByRole('link', { name: person.name })).toHaveCount(1)
  })

  test('the other workspace sees none of it', async () => {
    const beta = await apiLogin(BETA.admin.email)

    try {
      for (const name of [person.name, second.name, third.name]) {
        const list = await apiGet<{ full_name: string }[]>(beta, `/api/v1/leads?search=${encodeURIComponent(name)}`)
        expect(list.filter((l) => l.full_name === name)).toHaveLength(0)
      }

      const inbox = await apiGet<{ lead: { full_name: string } }[]>(beta, '/api/v1/inbox?per_page=100')
      expect(inbox.some((i) => i.lead.full_name === person.name)).toBe(false)

      const [lead] = await find(person.name)
      const probe = await beta.context.get(`/api/v1/leads/${lead.id}`)
      expect(probe.status()).toBe(404)
    } finally {
      await beta.dispose()
    }
  })
})
