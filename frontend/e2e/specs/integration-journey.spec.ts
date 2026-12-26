import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost, postWebhook, type ApiSession } from '../fixtures/api'
import { ALPHA, BETA } from '../fixtures/data'
import { openChannel } from '../fixtures/integrations'
import { authenticateAs } from '../fixtures/pages'
import { artisan, resetFixtures } from '../fixtures/seed'

interface Card { key: string; status: string | null; rows_in: number | null; failed: number; recommended?: unknown; send_down?: { group: string; actor: string | null; failures: number; holds: { rules: number; campaigns: number } } | null }

/** Writes outbound email rows to the first lead of a workspace, as the sender would leave them. */
const writeMail = (slug: string, outcome: 'fail' | 'ok', times: number) => {
  const code = `
    $t = \\App\\Models\\Tenant::where('slug', '${slug}')->firstOrFail();
    app(\\App\\Support\\TenantContext::class)->withTenant($t, function () {
      $lead = \\App\\Models\\Lead::query()->orderBy('id')->firstOrFail();
      for ($i = 0; $i < ${times}; $i++) {
        \\App\\Models\\LeadMessage::create([
          'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'email', 'provider' => 'smtp', 'body' => 'x', 'subject' => 's',
          'status' => '${outcome === 'ok' ? 'sent' : 'failed'}',
          'sent_at' => ${outcome === 'ok' ? 'now()' : 'null'}, 'failed_at' => ${outcome === 'ok' ? 'null' : 'now()'},
          'failure_reason' => ${outcome === 'ok' ? 'null' : `'535 5.7.8 Username and password not accepted'`},
        ]);
      }
    });`
  artisan(['tinker', `--execute=${code}`], { BCRYPT_ROUNDS: '4' })
}

const email = async (session: ApiSession) => (await apiGet<{ channels: Card[] }>(session, '/api/v1/integrations/hub')).channels.find((c) => c.key === 'email')!


/**
 * Link, a customer arrives, the mail login is refused, the board says why and whose move it is, what depends on it stops,
 * and one message that goes through heals it. Fakes only: the refusals are written as the sender writes them, through the
 * app's own models in the fixture workspace; nothing leaves the machine and no platform is called.
 */
test.describe('Integration journey: link, arrive, fail, tell the owner, heal', () => {
  test.describe.configure({ mode: 'serial' })

  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  let admin: ApiSession
  let betaAdmin: ApiSession
  const stamp = String(Date.now()).slice(-6)

  test.beforeAll(async () => {
    admin = await apiLogin(ALPHA.admin.email)
    betaAdmin = await apiLogin(BETA.admin.email)
  })

  test.afterAll(async () => {
    await admin.dispose()
    await betaAdmin.dispose()
  })

  test('a customer arrives through the linked webhook and the card counts it', async () => {
    const integrations = await apiGet<{ integrations: Array<{ integration: { id: string } | null; provider: string }> }>(admin, '/api/v1/integrations')
    const hook = integrations.integrations.find((i) => i.provider === 'generic_webhook')!
    const created = await (await apiPost(admin, `/api/v1/integrations/${hook.integration!.id}/webhooks`, { label: 'E2E integration journey' })).json()
    const url = created.data.endpoint.url as string
    const key = url.split('/webhooks/')[1].split('/')[0]

    expect((await postWebhook(key, created.data.secret as string, { name: `عميل الربط ${stamp}`, mobile: `05${stamp}77`, platform: 'fb', campaign_name: 'حملة الربط' })).status()).toBe(200)

    const cards = (await apiGet<{ channels: Card[] }>(admin, '/api/v1/integrations/hub')).channels
    expect(cards.find((c) => c.key === 'generic_webhook')?.rows_in ?? 0).toBeGreaterThan(0)
  })

  test('two refused mail logins: the card fails, says why and whose move it is', async () => {
    expect((await email(admin)).send_down ?? null).toBeNull()

    writeMail(ALPHA.slug, 'fail', 2)

    const card = await email(admin)
    expect(card.status).toBe('failing')
    expect(card.send_down?.group).toBe('mail_credentials')
    expect(card.send_down?.failures).toBe(2)
    expect(['owner', 'admin']).toContain(card.send_down?.actor)
  })

  test('the person sees the reason on the channel, and another workspace sees nothing', async ({ page }) => {
    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/integrations')
    await openChannel(page, 'email')
    await expect(page.getByTestId('send-down')).toBeVisible()
    await expect(page.getByTestId('send-down-reason')).toBeVisible()

    expect((await email(betaAdmin)).send_down ?? null).toBeNull()
  })

  test('one message that goes through heals the channel', async () => {
    writeMail(ALPHA.slug, 'ok', 1)

    const card = await email(admin)
    // The channel works again: nothing is stopped, nothing is recommended, and the two refused messages (older than the success)
    // no longer make the card red. They stay listed in the failure queue to retry or dismiss.
    expect(card.send_down ?? null).toBeNull()
    expect(card.recommended ?? null).toBeNull()
    expect(card.status).not.toBe('failing')
    expect(card.failed).toBe(0)
  })
})
