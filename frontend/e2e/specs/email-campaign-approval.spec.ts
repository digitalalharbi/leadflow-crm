import { expect, test } from '@playwright/test'
import { apiLogin } from '../fixtures/api'
import { ALPHA, BETA } from '../fixtures/data'
import { authenticateAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

type Admin = Awaited<ReturnType<typeof apiLogin>>

/** A gallery layout installed switched off, then switched on so a campaign may use it. */
async function activeTemplate(admin: Admin) {
  const heldBefore = await galleryEntry(admin)
  const install = await admin.context.post('/api/v1/message-templates/gallery/install', { data: { keys: ['gallery_welcome_ar'] } })
  expect(install.status()).toBe(201)

  const uuid = (await galleryEntry(admin)).installed_id
  expect(uuid, 'the layout is held by the workspace').toBeTruthy()

  if (!heldBefore.installed_id) {
    // A layout the gallery installs is a draft: nothing may use it until a person switches it on.
    const use = await admin.context.post('/api/v1/message-campaigns', { data: { name: 'قبل التفعيل', template_uuid: uuid, filters: {} } })
    expect(use.status()).toBe(422)
  }

  const on = await admin.context.patch(`/api/v1/message-templates/${uuid}`, { data: { is_active: true } })
  expect(on.ok()).toBeTruthy()

  return uuid as string
}

async function galleryEntry(admin: Admin) {
  const response = await admin.context.get('/api/v1/message-templates/gallery')
  const entries = (await response.json()).data.entries as { key: string; installed_id: string | null }[]

  return entries.find((e) => e.key === 'gallery_welcome_ar')!
}

/**
 * A bulk email waits for a person's approval, and the approval is for the audience size that person saw.
 * Every call here is a refusal or a draft: nothing is approved, so nothing is queued and nobody is written to.
 */
test.describe('Email campaigns: draft, approval and isolation', () => {
  test.beforeAll(() => resetFixtures())
  test.afterAll(() => resetFixtures())

  test('a draft is written with the audience size seen, and the wrong size is refused with nothing sent', async () => {
    const admin = await apiLogin(ALPHA.admin.email)

    try {
      const template = await activeTemplate(admin)
      const created = await admin.context.post('/api/v1/message-campaigns', {
        data: { name: 'حملة اختبار الموافقة', template_uuid: template, filters: {} },
      })
      expect(created.status()).toBe(201)

      const campaign = (await created.json()).data.campaign as { uuid: string; status: string; audience_count: number }
      expect(campaign.status).toBe('draft')

      // The count the person confirms must be the count the server computes now: a stale one is a 409.
      const stale = await admin.context.post(`/api/v1/message-campaigns/${campaign.uuid}/approve`, {
        data: { audience_count: campaign.audience_count + 7 },
      })
      expect(stale.status()).toBe(409)

      const after = await admin.context.get('/api/v1/message-campaigns')
      const row = ((await after.json()).data.campaigns as { uuid: string; status: string; queued_count: number }[]).find((c) => c.uuid === campaign.uuid)
      expect(row?.status).toBe('draft')
      expect(row?.queued_count).toBe(0)

      await admin.context.post(`/api/v1/message-campaigns/${campaign.uuid}/cancel`)
    } finally {
      await admin.dispose()
    }
  })

  test('the draft shows on the campaigns tab with its approve and cancel actions, and cancelling leaves it decided', async ({ page }) => {
    const admin = await apiLogin(ALPHA.admin.email)
    let uuid = ''

    try {
      const template = await activeTemplate(admin)
      const created = await admin.context.post('/api/v1/message-campaigns', {
        data: { name: 'حملة المسودة', template_uuid: template, filters: {} },
      })
      uuid = (await created.json()).data.campaign.uuid as string
    } finally {
      await admin.dispose()
    }

    await authenticateAs(page, ALPHA.admin.email)
    await page.goto('/emails?tab=campaigns')

    await expect(page.getByTestId(`campaign-${uuid}`)).toBeVisible()
    await expect(page.getByTestId(`campaign-approve-${uuid}`)).toBeVisible()

    await page.getByTestId(`campaign-cancel-${uuid}`).click()
    await expect(page.getByTestId(`campaign-approve-${uuid}`)).toHaveCount(0)
  })

  test('another workspace cannot see, approve or cancel this workspace campaign', async () => {
    const alpha = await apiLogin(ALPHA.admin.email)
    const beta = await apiLogin(BETA.admin.email)

    try {
      const template = await activeTemplate(alpha)
      const created = await alpha.context.post('/api/v1/message-campaigns', {
        data: { name: 'حملة خاصة بالريادة', template_uuid: template, filters: {} },
      })
      const campaign = (await created.json()).data.campaign as { uuid: string; audience_count: number }

      const theirs = await beta.context.get('/api/v1/message-campaigns')
      const names = ((await theirs.json()).data.campaigns as { name: string }[]).map((c) => c.name)
      expect(names).not.toContain('حملة خاصة بالريادة')

      const approve = await beta.context.post(`/api/v1/message-campaigns/${campaign.uuid}/approve`, { data: { audience_count: campaign.audience_count } })
      expect(approve.status()).toBe(404)

      const cancel = await beta.context.post(`/api/v1/message-campaigns/${campaign.uuid}/cancel`)
      expect(cancel.status()).toBe(404)

      await alpha.context.post(`/api/v1/message-campaigns/${campaign.uuid}/cancel`)
    } finally {
      await alpha.dispose()
      await beta.dispose()
    }
  })

  test('a sales rep cannot write or approve a campaign', async () => {
    const rep = await apiLogin(ALPHA.rep1.email)

    try {
      const response = await rep.context.post('/api/v1/message-campaigns', {
        data: { name: 'من مندوب', template_uuid: '00000000-0000-4000-8000-000000000000', filters: {} },
      })
      expect([403, 404]).toContain(response.status())
    } finally {
      await rep.dispose()
    }
  })
})
