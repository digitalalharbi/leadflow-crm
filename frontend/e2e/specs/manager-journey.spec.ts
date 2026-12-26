import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost, postWebhook, type ApiSession } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * رحلة مدير المبيعات: a lead arrives, the manager hands it to a rep, the rep works it, and the manager
 * sees the effect, with the server confirming each step. Fake providers only; no customer is contacted.
 */
test.describe('رحلة مدير المبيعات', () => {
  test.describe.configure({ mode: 'serial' })
  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  const stamp = String(Date.now()).slice(-6)
  const name = `عميل رحلة المدير ${stamp}`
  let manager: ApiSession
  let rep1: ApiSession
  let rep2: ApiSession
  let leadId = ''

  test.beforeAll(async () => {
    manager = await apiLogin(ALPHA.salesManager.email)
    rep1 = await apiLogin(ALPHA.rep1.email)
    rep2 = await apiLogin(ALPHA.rep2.email)
  })

  test('the lead arrives by webhook and the manager hands it to a rep', async () => {
    const admin = await apiLogin(ALPHA.admin.email)
    const integrations = await apiGet<{ integrations: Array<{ integration: { id: string } | null; provider: string }> }>(admin, '/api/v1/integrations')
    const hook = integrations.integrations.find((i) => i.provider === 'generic_webhook')!
    const created = await (await apiPost(admin, `/api/v1/integrations/${hook.integration!.id}/webhooks`, { label: 'E2E manager journey' })).json()
    const key = (created.data.endpoint.url as string).split('/webhooks/')[1].split('/')[0]
    const secret = created.data.secret as string

    expect((await postWebhook(key, secret, { name, mobile: `05${stamp}77`, platform: 'fb', campaign_name: 'حملة رحلة المدير' })).status()).toBe(200)

    const found = (await apiGet<{ id: string; full_name: string }[]>(manager, `/api/v1/leads?search=${encodeURIComponent(name)}`)).filter((l) => l.full_name === name)
    expect(found).toHaveLength(1)
    leadId = found[0].id

    const people = await apiGet<{ users: { id: string; name: string }[] }>(manager, '/api/v1/users/assignable')
    const rep = people.users.find((u) => u.name === ALPHA.rep1.name)!
    expect((await apiPost(manager, `/api/v1/leads/${leadId}/assign`, { assigned_to: rep.id })).ok()).toBe(true)

    // The server says it is the rep's now, and the journey records the assignment.
    const lead = await apiGet<{ lead: { assignee: { name: string } | null } }>(manager, `/api/v1/leads/${leadId}`)
    expect(lead.lead.assignee?.name).toBe(ALPHA.rep1.name)
    const journey = await apiGet<{ entries: { type: string | null }[] }>(manager, `/api/v1/leads/${leadId}/journey`)
    // The server sends the activity type; the screen words it in the reader's language.
    expect(journey.entries.some((e) => e.type === 'assigned')).toBe(true)
  })

  test('the rep sees it, another rep cannot', async () => {
    expect((await rep1.context.get(`/api/v1/leads/${leadId}/workspace`)).status()).toBe(200)
    expect([403, 404]).toContain((await rep2.context.get(`/api/v1/leads/${leadId}/workspace`)).status())
    expect([403, 404]).toContain((await rep2.context.get(`/api/v1/leads/${leadId}`)).status())
  })

  test('the rep records an outcome and the manager sees the effect', async () => {
    const before = await apiGet<{ past_actions: unknown[] }>(manager, `/api/v1/leads/${leadId}/workspace`)

    const outcome = await apiPost(rep1, '/api/v1/work/outcome', { lead_id: leadId, outcome: 'no_answer' })
    expect(outcome.ok()).toBe(true)

    const after = await apiGet<{ past_actions: unknown[]; stage: { dwell_days: number }; next_action: { reason: string } }>(manager, `/api/v1/leads/${leadId}/workspace`)
    expect(after.past_actions.length).toBeGreaterThan(before.past_actions.length)
    expect(after.stage.dwell_days).toBeGreaterThanOrEqual(0)
    expect(after.next_action.reason).not.toBe('')
  })

  test('the manager opens the customer and sees how long, what was done and what is next', async ({ page }) => {
    await signInAs(page, ALPHA.salesManager.email)
    await page.goto(`/leads/${leadId}`)

    const card = page.getByTestId('lead-workspace')
    await expect(card).toBeVisible()
    await expect(page.getByTestId('workspace-dwell')).toContainText(/يوم|جديد|تم التواصل/)
    await expect(page.getByTestId('workspace-upcoming')).toBeVisible()
    await expect(page.getByTestId('workspace-past')).toBeVisible()
  })

  test('the manager sets a goal from the pipeline and the server holds it; a rep has no form', async ({ page }) => {
    await signInAs(page, ALPHA.salesManager.email)
    await page.goto('/pipeline')

    await expect(page.getByTestId('sales-goals')).toBeVisible()
    await page.getByTestId('goal-metric-won').click()
    await page.getByTestId('goal-target').fill('7')
    await page.getByTestId('goal-save').click()

    await expect(async () => {
      const goals = await apiGet<{ goals: { metric: string; target: number; user: unknown }[] }>(manager, '/api/v1/sales/goals')
      expect(goals.goals.some((g) => g.metric === 'won' && g.target === 7 && g.user === null)).toBe(true)
    }).toPass({ timeout: 10_000 })

    // The rep sees no form, and reads no one else's goal.
    const repGoals = await apiGet<{ goals: { user: { name: string } | null }[] }>(rep1, '/api/v1/sales/goals')
    expect(repGoals.goals.every((g) => g.user === null || g.user.name === ALPHA.rep1.name)).toBe(true)
    expect((await rep1.context.put('/api/v1/sales/goals', { data: { period: new Date().toISOString().slice(0, 7), metric: 'won', target: 99 } })).status()).toBe(403)
  })
})
