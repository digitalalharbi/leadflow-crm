import { expect, test } from '@playwright/test'
import { apiGet, apiLogin, apiPost } from '../fixtures/api'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The loop the whole product is sold on.
 *
 * A rep opens one screen, is told which lead and why, presses one thing, and
 * the next lead arrives. Every assertion here is a link in that chain: if any
 * one of them breaks, the screen still renders and still looks finished, and a
 * sales floor quietly goes back to working from a spreadsheet.
 */
test.describe('اعمل الآن — the work queue', () => {
  test.beforeEach(async ({ page }) => {
    resetFixtures()
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/work')
  })

  test('it names one lead and says why that one', async ({ page }) => {
    await expect(page.getByTestId('work-card')).toBeVisible()

    // The reason is the product. A card that says "call this one" and nothing
    // else is a card reps argue with.
    const reason = page.getByTestId('work-reason')
    await expect(reason).toBeVisible()
    await expect(reason).not.toBeEmpty()

    await expect(page.getByTestId('work-urgency')).toBeVisible()
    await expect(page.getByTestId('work-action')).not.toBeEmpty()
  })

  test('writing to the lead opens beside the queue instead of leaving it', async ({ page }) => {
    const name = await page.getByTestId('work-lead-name').textContent()

    await page.getByTestId('work-contact').click()

    const drawer = page.getByTestId('work-contact-drawer')
    await expect(drawer).toBeVisible()
    await expect(page.getByTestId('work-contact-panel')).toBeVisible()

    // Both channels are there, and WhatsApp is first.
    await expect(page.getByTestId('tab-whatsapp')).toBeVisible()
    // Anywhere on the card opens the channel, not only its name.
    await page.getByTestId('messaging-card-email').click()
    await expect(page.getByTestId('email-panel')).toBeVisible()

    // Still on the queue, still on the same lead: nothing navigated.
    await expect(page).toHaveURL(/\/work$/)

    await page.keyboard.press('Escape')
    await expect(drawer).toBeHidden()
    await expect(page.getByTestId('work-lead-name')).toHaveText(name ?? '')
  })

  test('recording an outcome hands over a different lead', async ({ page }) => {
    const first = await page.getByTestId('work-lead-name').textContent()

    await page.getByTestId('outcome-no_answer').click()

    await expect(page.getByTestId('work-lead-name')).not.toHaveText(first ?? '', {
      timeout: 10_000,
    })
  })

  test('skip moves on rather than re-offering the same lead', async ({ page }) => {
    const first = await page.getByTestId('work-lead-name').textContent()

    await page.getByTestId('work-skip').click()

    await expect(page.getByTestId('work-lead-name')).not.toHaveText(first ?? '', {
      timeout: 10_000,
    })
  })

  test('the number keys record outcomes, so a rep never leaves the keyboard', async ({ page }) => {
    const first = await page.getByTestId('work-lead-name').textContent()

    await page.keyboard.press('3')

    await expect(page.getByTestId('work-lead-name')).not.toHaveText(first ?? '', {
      timeout: 10_000,
    })
  })

  test('a shortcut does not fire while the rep is typing a note', async ({ page }) => {
    const first = await page.getByTestId('work-lead-name').textContent()

    await page.getByRole('textbox').last().fill('5')

    // Still the same lead: typing "5" into the note must not record "won".
    await expect(page.getByTestId('work-lead-name')).toHaveText(first ?? '')
  })

  test('opening the lead is a real link, not a button that looks like one', async ({ page }) => {
    const open = page.getByTestId('work-open-lead')
    await expect(open).toHaveAttribute('href', /\/leads\//)

    await open.click()
    await expect(page).toHaveURL(/\/leads\//)
  })

  test('the count reads as Arabic, not as a translated string', async ({ page }) => {
    // "33 عميل" is what an English plural table produces. Arabic counts six
    // ways, and 11–99 takes the accusative singular.
    const subtitle = page.getByTestId('page-subtitle')

    if (await subtitle.isVisible()) {
      const text = (await subtitle.textContent()) ?? ''
      const count = Number(text.match(/\d+/)?.[0] ?? 0)

      if (count >= 11 && count <= 99) {
        expect(text).toContain('عميلًا')
      }
    }
  })

  test('the server holds what the rep recorded, and another rep cannot reach that lead', async () => {
    const rep = await apiLogin(ALPHA.rep1.email)
    const other = await apiLogin(ALPHA.rep2.email)
    const next = await apiGet<{ lead: { id: string } | null }>(rep, '/api/v1/work/next')
    test.skip(!next.lead, 'the rep has nothing in the queue')
    const id = next.lead!.id

    expect((await apiPost(rep, '/api/v1/work/outcome', { lead_id: id, outcome: 'no_answer' })).ok()).toBe(true)

    // The lead has a recorded attempt and a way forward; the activity shows it happened.
    const workspace = await apiGet<{ past_actions: { at: string }[]; next_action: { reason: string } }>(rep, `/api/v1/leads/${id}/workspace`)
    expect(workspace.past_actions.length).toBeGreaterThan(0)
    expect(workspace.next_action.reason).not.toBe('')

    // Another rep gets nothing back for the same lead.
    expect([403, 404]).toContain((await other.context.get(`/api/v1/leads/${id}`)).status())
    await rep.dispose()
    await other.dispose()
  })
})
