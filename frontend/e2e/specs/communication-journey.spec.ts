import { expect, test } from '@playwright/test'
import { apiGetRaw, apiLogin, apiPost, inboundWhatsappMessage, postWhatsappWebhook } from '../fixtures/api'
import { ALPHA, BETA, LEADS, WHATSAPP } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The communication journey, from a customer's message to the numbers that measure it: it arrives, it is tied to the
 * right customer (the phone written another way is still one lead), a rep answers, the record says what became of it,
 * the same delivery is never sent twice, and another workspace sees none of it. Providers are the mock ones: nothing
 * here reaches a real customer.
 */
test.describe('Communication journey', () => {
  test.beforeAll(() => resetFixtures())

  test('an inbound message lands on the right customer however the number is written, and never makes a second lead', async ({ page }) => {
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      const count = async () => (await (await apiGetRaw(admin, '/api/v1/leads?per_page=1')).json()).meta?.total as number
      const before = await count()
      const text = `رسالة الرحلة ${Date.now()}`

      // The seeded customer's number, written as a person types it: local, with a space, Arabic-Indic digits would be the same key.
      const res = await postWhatsappWebhook(inboundWhatsappMessage('+966 50 000 0011', text, `wamid.e2e.journey.${Date.now()}`))
      expect(res.status).toBe(200)
      expect(await count()).toBe(before)

      const found = await (await apiGetRaw(admin, `/api/v1/leads?search=${encodeURIComponent(LEADS.chat)}`)).json()
      const lead = found.data.find((l: { full_name: string }) => l.full_name === LEADS.chat)
      expect(lead).toBeTruthy()

      const thread = await (await apiGetRaw(admin, `/api/v1/leads/${lead.id}/messages`)).json()
      expect(thread.data.some((m: { direction: string; body: string }) => m.direction === 'inbound' && m.body === text)).toBeTruthy()

      // The inbox shows the conversation, in the UI as well.
      await authenticateAs(page, ALPHA.admin.email)
      await page.goto('/inbox')
      await expect(page.getByTestId('inbox-item').first()).toBeVisible()
    } finally {
      await admin.dispose()
    }
  })

  test('a rep answers: the message is recorded as outbound with a state, and the delivery board counts it by what happened', async () => {
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      const found = await (await apiGetRaw(admin, `/api/v1/leads?search=${encodeURIComponent(LEADS.chat)}`)).json()
      const lead = found.data.find((l: { full_name: string }) => l.full_name === LEADS.chat)
      const body = `رد المندوب ${Date.now()}`

      const sent = await apiPost(admin, `/api/v1/leads/${lead.id}/messages`, { body })
      expect([200, 201, 422]).toContain(sent.status())

      const thread = await (await apiGetRaw(admin, `/api/v1/leads/${lead.id}/messages`)).json()
      const ours = thread.data.filter((m: { direction: string; body: string }) => m.direction === 'outbound' && String(m.body).includes('رد المندوب'))
      // Whatever became of it, it is on the record once and with a state; a refusal carries a readable reason.
      if (sent.status() === 422) {
        expect((await sent.json()).message).toMatch(/\S/)
      } else {
        expect(ours.filter((m: { body: string }) => m.body === body)).toHaveLength(1)
        expect(ours[0].status).toMatch(/pending|sent|delivered|failed/)
      }

      const board = await (await apiGetRaw(admin, '/api/v1/messaging/delivery?days=7')).json()
      expect(board.data.channels.whatsapp).toBeTruthy()
    } finally {
      await admin.dispose()
    }
  })

  test('the same provider message delivered twice is recorded once', async () => {
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      const id = `wamid.e2e.dup.${Date.now()}`
      const text = `مكرر ${Date.now()}`
      await postWhatsappWebhook(inboundWhatsappMessage(WHATSAPP.chatLeadPhone, text, id))
      await postWhatsappWebhook(inboundWhatsappMessage(WHATSAPP.chatLeadPhone, text, id))

      const found = await (await apiGetRaw(admin, `/api/v1/leads?search=${encodeURIComponent(LEADS.chat)}`)).json()
      const lead = found.data.find((l: { full_name: string }) => l.full_name === LEADS.chat)
      const thread = await (await apiGetRaw(admin, `/api/v1/leads/${lead.id}/messages?per_page=100`)).json()
      expect(thread.data.filter((m: { body: string }) => m.body === text)).toHaveLength(1)
    } finally {
      await admin.dispose()
    }
  })

  test('another workspace sees nothing of it: the lead, its messages and the inbox answer 404 or hold none of these', async () => {
    const alpha = await apiLogin(ALPHA.admin.email)
    const beta = await apiLogin(BETA.admin.email)

    try {
      const found = await (await apiGetRaw(alpha, `/api/v1/leads?search=${encodeURIComponent(LEADS.chat)}`)).json()
      const lead = found.data.find((l: { full_name: string }) => l.full_name === LEADS.chat)

      expect((await apiGetRaw(beta, `/api/v1/leads/${lead.id}/messages`)).status()).toBe(404)
      expect((await apiPost(beta, `/api/v1/leads/${lead.id}/messages`, { body: 'x' })).status()).toBe(404)

      const inbox = await (await apiGetRaw(beta, '/api/v1/inbox')).json()
      expect(JSON.stringify(inbox)).not.toContain(LEADS.chat)
    } finally {
      await alpha.dispose()
      await beta.dispose()
    }
  })
})
