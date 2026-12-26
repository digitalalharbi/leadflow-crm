import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost, postWebhook, type ApiSession } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { openLeadByName, signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * A customer who was lost comes back through a different campaign. Over the real API and in the browser, with a fake
 * provider only: the lead is lost with its reason, the same person posts again from another campaign (the number written
 * another way), and the product must keep ONE lead, reopen it as new, clear the loss, count the return, remember both
 * campaigns, and say so on the lead.
 */
test.describe('رحلة إعادة تنشيط عميل خسرناه', () => {
  test.describe.configure({ mode: 'serial' })

  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  const stamp = String(Date.now()).slice(-6)
  const person = { name: `عميل عائد ${stamp}`, mobile: `05${stamp}77` }
  const another = `966${person.mobile.slice(1)}`

  let admin: ApiSession
  let key = ''
  let secret = ''
  let id = ''

  const lead = async () => (await apiGet<{ lead: { id: string; status: string; re_engaged_count: number; lost_reason?: { label: string } | null } }>(admin, `/api/v1/leads/${id}`)).lead

  test.beforeAll(async () => {
    admin = await apiLogin(ALPHA.admin.email)
    const integrations = await apiGet<{ integrations: Array<{ integration: { id: string } | null; provider: string }> }>(admin, '/api/v1/integrations')
    const hook = integrations.integrations.find((i) => i.provider === 'generic_webhook')!
    const created = await (await apiPost(admin, `/api/v1/integrations/${hook.integration!.id}/webhooks`, { label: 'E2E reactivation' })).json()
    key = (created.data.endpoint.url as string).split('/webhooks/')[1].split('/')[0]
    secret = created.data.secret as string
  })

  test.afterAll(async () => {
    await admin.dispose()
  })

  test('the lead arrives from the first campaign and is lost with a reason', async () => {
    expect((await postWebhook(key, secret, { name: person.name, mobile: person.mobile, platform: 'fb', campaign_name: `حملة أولى ${stamp}` })).status()).toBe(200)
    const found = await apiGet<{ id: string; full_name: string }[]>(admin, `/api/v1/leads?search=${encodeURIComponent(person.name)}`)
    id = found.find((l) => l.full_name === person.name)!.id

    const { lost_reasons: reasons } = await apiGet<{ lost_reasons: { id: string }[] }>(admin, '/api/v1/settings')
    expect((await apiPost(admin, `/api/v1/leads/${id}/status`, { status: 'lost', lost_reason_id: reasons[0].id })).ok()).toBe(true)
    const lost = await lead()
    expect(lost.status).toBe('lost')
    expect(lost.lost_reason).toBeTruthy()
  })

  test('the same person returns from another campaign, the number written another way: one lead, reopened', async () => {
    expect((await postWebhook(key, secret, { name: person.name, mobile: another, platform: 'snapchat', campaign_name: `حملة ثانية ${stamp}` })).status()).toBe(200)

    const found = await apiGet<{ id: string; full_name: string }[]>(admin, `/api/v1/leads?search=${encodeURIComponent(person.name)}`)
    expect(found.filter((l) => l.full_name === person.name)).toHaveLength(1)

    const back = await lead()
    expect(back.status).toBe('new')
    expect(back.lost_reason ?? null).toBeNull()
    expect(back.re_engaged_count).toBe(1)
  })

  test('the lead page says the customer came back', async ({ page }) => {
    await signInAs(page, ALPHA.admin.email)
    await openLeadByName(page, person.name)
    await expect(page.getByText('عاد للتفاعل 1 مرة').first()).toBeVisible()
    await expect(page.getByTestId('lead-status-badge')).toBeVisible()
  })
})
