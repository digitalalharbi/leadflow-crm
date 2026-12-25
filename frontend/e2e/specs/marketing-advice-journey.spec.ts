import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost, postWebhook, type ApiSession } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { authenticateAs, openReportTab } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The marketing manager's decision road, extending marketing-journey.spec.ts, with fake providers only (lead-form payloads
 * go to the workspace's own webhook; nothing reaches an ad platform and nobody is contacted):
 *
 *   one source brings leads nobody qualifies (snap and snapchat are one source) and another brings qualified ones ->
 *   the advice names the first source and not the second -> the marketing screen proposes the review ->
 *   a manager approves it in the shared action list -> the decision is recorded and the advice no longer offers it again.
 *
 * THE BASE RATE: the advice judges a source against the workspace's own qualified share, and the shared fixtures already
 * hold leads. `NOISY` unqualified leads on one source and `GOOD` qualified ones on another must pull the workspace's share
 * far above twice the noisy source's; tune the two constants when the fixture workspace changes. Written without a run:
 * it needs the heavy lock and one browser at a time.
 */
const NOISY = 14
const GOOD = 40

test.describe('رحلة قرار مدير التسويق من المصدر إلى الاعتماد', () => {
  test.describe.configure({ mode: 'serial' })

  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  const stamp = String(Date.now()).slice(-6)
  let admin: ApiSession
  let key = ''
  let secret = ''

  type Advice = { level: string; subject: { id: string }; state: string; recommended: { id: string; status: string } | null }
  const advice = async () => (await apiGet<{ advice: Advice[] }>(admin, '/api/v1/campaigns/advice?days=30')).advice
  const sourceRow = async (family: string) => (await advice()).find((a) => a.level === 'source' && a.subject.id === family)

  test.beforeAll(async () => {
    admin = await apiLogin(ALPHA.admin.email)
    const integrations = await apiGet<{ integrations: Array<{ integration: { id: string } | null; provider: string }> }>(admin, '/api/v1/integrations')
    const hook = integrations.integrations.find((i) => i.provider === 'generic_webhook')!
    const created = await (await apiPost(admin, `/api/v1/integrations/${hook.integration!.id}/webhooks`, { label: 'E2E advice journey' })).json()
    key = (created.data.endpoint.url as string).split('/webhooks/')[1].split('/')[0]
    secret = created.data.secret as string
  })

  test.afterAll(async () => {
    await admin.dispose()
  })

  test('two spellings of one source bring unqualified leads, another source brings qualified ones', async () => {
    for (let i = 0; i < NOISY; i += 1) {
      const res = await postWebhook(key, secret, { name: `عميل مزعج ${i} ${stamp}`, mobile: `05${stamp}${String(i).padStart(2, '0')}`, platform: i % 2 === 0 ? 'snap' : 'snapchat' })
      expect(res.status()).toBe(200)
    }

    for (let i = 0; i < GOOD; i += 1) {
      const name = `عميل جيد ${i} ${stamp}`
      expect((await postWebhook(key, secret, { name, mobile: `05${stamp}9${String(i).padStart(2, '0')}`.slice(0, 10), platform: 'tiktok' })).status()).toBe(200)
      const found = (await apiGet<{ id: string; full_name: string }[]>(admin, `/api/v1/leads?search=${encodeURIComponent(name)}`)).find((l) => l.full_name === name)!
      for (const status of ['contacted', 'qualified']) expect((await apiPost(admin, `/api/v1/leads/${found.id}/status`, { status })).ok()).toBe(true)
    }
  })

  test('the advice names the unqualified source once, and not the qualified one', async () => {
    const rows = await advice()
    expect(rows.filter((a) => a.level === 'source' && a.subject.id === 'snapchat')).toHaveLength(1)
    expect(rows.find((a) => a.level === 'source' && a.subject.id === 'tiktok')).toBeUndefined()
    expect((await sourceRow('snapchat'))!.state).toBe('advice')
  })

  test('the marketing screen proposes it and a manager approves it in the shared list', async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/reports')
    await openReportTab(page, 'marketing')

    await page.getByTestId('advice-row').filter({ hasText: 'snapchat' }).first().getByTestId('advice-propose').click()
    await expect.poll(async () => (await sourceRow('snapchat'))?.recommended?.status).toBe('proposed')

    const id = (await sourceRow('snapchat'))!.recommended!.id
    await page.reload()
    await openReportTab(page, 'marketing')
    await page.getByTestId(`recommended-approve-${id}`).click()

    await expect.poll(async () => (await apiGet<{ actions: { id: string; status: string }[] }>(admin, '/api/v1/recommended-actions')).actions.find((a) => a.id === id)?.status).toBe('approved')
  })

  test('once decided, the source is not offered again', async () => {
    const row = await sourceRow('snapchat')
    expect(row?.state).toBe('waiting')
    expect(row?.recommended?.status).toBe('approved')
  })
})
