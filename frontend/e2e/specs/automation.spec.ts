import { expect, test } from '@playwright/test'
import { ALPHA } from '../fixtures/data'
import { signInAs } from '../fixtures/pages'
import { resetFixtures } from '../fixtures/seed'

/**
 * The rules screen.
 *
 * The assertion that matters most is that a rule built in this editor actually
 * saves. The API validates every field, operator and action against a closed
 * list, and a builder carrying its own copy of that vocabulary would eventually
 * offer something the server rejects — which a customer would meet as a
 * validation error on a rule they had already finished writing.
 */
/** The ready-made rules have their own tab, apart from the rules the workspace runs. */
async function openReady(page: import('@playwright/test').Page) {
  await page.getByRole('tab', { name: /القوالب/ }).click()
  await expect(page.getByTestId('template-gallery')).toBeVisible()
}

/** Back to the workspace's own rules, where an added template now is (switched off). */
async function openRules(page: import('@playwright/test').Page) {
  await page.getByRole('tab', { name: /^القواعد/ }).click()
}

test.describe('الأتمتة — rules', () => {
  test.beforeEach(async ({ page }) => {
    resetFixtures()
    await signInAs(page, ALPHA.admin.email)
    await page.goto('/automation')
  })

  test('a template installs, and installs switched off', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-hot_lead_priority').click()
    await openRules(page)

    const rules = page.getByTestId('rules-list')
    await expect(rules).toContainText('اهتمام مرتفع')

    // Off, deliberately: a rule that runs the moment somebody clicks a card
    // messages real customers before anyone has read what it does.
    await expect(rules).toContainText('متوقفة')
  })

  test('an installed template leaves the gallery', async ({ page }) => {
    await openReady(page)
    await expect(page.getByTestId('install-lost_stop_chasing')).toBeVisible()

    await page.getByTestId('install-lost_stop_chasing').click()
    await expect(page.getByTestId('install-lost_stop_chasing')).toHaveCount(0)

    await openRules(page)
    await expect(page.getByTestId('rules-list')).toContainText('خسارة')
  })

  test('a rule built in the editor is one the API accepts', async ({ page }) => {
    await page.getByRole('button', { name: 'قاعدة جديدة' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByTestId('rule-name').fill('قاعدة من الاختبار')
    // The editor shows one named step at a time: event, condition, action, wait.
    await dialog.getByTestId('rule-step-condition').click()
    await dialog.getByTestId('add-condition').click()
    await dialog.getByTestId('save-rule').click()

    // Saved, not rejected: the editor only offers what the server allows.
    await expect(page.getByTestId('rules-list')).toContainText('قاعدة من الاختبار')
  })

  test('the rule editor picks by tapping chips, never from a list', async ({ page }) => {
    await page.getByRole('button', { name: 'قاعدة جديدة' }).click()

    const dialog = page.getByRole('dialog')
    await expect(dialog.locator('select')).toHaveCount(0)
    await dialog.getByTestId('rule-step-condition').click()
    await dialog.getByTestId('add-condition').click()
    await expect(dialog.getByTestId('condition-field-option-city')).toBeVisible()
    await expect(dialog.getByRole('listbox')).toHaveCount(0)
    await expect(dialog.getByRole('combobox')).toHaveCount(0)
  })

  test('a rule drawn as a flow of cards is one the API accepts', async ({ page }) => {
    await page.getByRole('button', { name: 'قاعدة جديدة' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByTestId('rule-name').fill('قاعدة من المخطط')
    await dialog.getByTestId('rule-view-flow').click()
    await expect(dialog.getByTestId('flow-builder')).toBeVisible()

    await dialog.getByTestId('flow-add-condition').click()
    await dialog.getByTestId('flow-add-action').click()
    await dialog.getByTestId('save-rule').click()

    // Same payload as the form: the server takes it without a complaint.
    await expect(page.getByTestId('rules-list')).toContainText('قاعدة من المخطط')
  })

  test('every action the editor offers is one the engine implements', async ({ page }) => {
    await page.getByRole('button', { name: 'قاعدة جديدة' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByTestId('rule-step-action').click()
    // The action type is a row of option chips, one per action the schema lists; each chip's test id ends with its key.
    const actions = dialog.getByTestId('action-type-0').getByRole('radio')

    /*
     * Wait for the options before reading them.
     *
     * The editor fills these options from the schema endpoint, so for the first
     * moments after the dialog opens it is legitimately empty — and an empty
     * list compared against an empty list is the one case where this test
     * would pass while proving nothing. Reading it early instead produced a
     * flake that failed once in a full run and passed on its own.
     */
    await expect(actions).not.toHaveCount(0)

    const offered = await actions.evaluateAll((chips) =>
      chips.map((chip) => (chip.getAttribute('data-testid') ?? '').replace('action-type-0-', '')),
    )

    expect(offered.length).toBeGreaterThan(0)

    // The schema endpoint is the single source; this proves the editor reads it
    // rather than carrying a hard-coded list that drifts.
    const schema = await page.evaluate(async () => {
      const token = localStorage.getItem('leadflow.token')
      const response = await fetch('/api/v1/automation/schema', {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
      })
      return (await response.json()).data.actions as string[]
    })

    expect(offered.sort()).toEqual(schema.sort())
  })

  test('preview says what a rule would match and changes nothing', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-hot_lead_priority').click()
    await openRules(page)
    await expect(page.getByTestId('rules-list')).toContainText('اهتمام مرتفع')

    await page.getByRole('button', { name: 'معاينة' }).first().click()

    const result = page.getByTestId('preview-result')
    await expect(result).toBeVisible()
    await expect(result).toContainText('المعاينة لا تنفّذ أي إجراء')
  })

  test('the preview also simulates the last seven days, as numbers, without carrying anything out', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-hot_lead_priority').click()
    await openRules(page)
    await page.getByRole('button', { name: 'معاينة' }).first().click()

    const sim = page.getByTestId('simulation')
    await expect(sim).toBeVisible()
    await expect(sim).toContainText('بلا تنفيذ فعلي')
    for (const key of ['leads', 'whatsapp', 'email', 'files', 'stages', 'escalations', 'notifications']) {
      await expect(sim.getByTestId(`sim-${key}`), `${key} tile`).toBeVisible()
      await expect(sim.getByTestId(`sim-${key}`)).toContainText(/\d/)
    }
    // Estimated qualified is a number or an honest dash — never a guess dressed as one.
    await expect(sim.getByTestId('sim-qualified')).toBeVisible()
    await expect(sim.getByTestId('sim-by-day')).toBeVisible()
    await expect(sim.getByTestId('sim-basis')).toContainText(/\S/)
  })

  test('the simulation can look back seven or thirty days', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-hot_lead_priority').click()
    await openRules(page)
    await page.getByRole('button', { name: 'معاينة' }).first().click()

    const sim = page.getByTestId('simulation')
    await expect(sim.getByTestId('sim-period-7')).toHaveAttribute('aria-pressed', 'true')
    await sim.getByTestId('sim-period-30').click()
    await expect(sim.getByTestId('sim-period-30')).toHaveAttribute('aria-pressed', 'true')
    await expect(sim).toContainText('30')
    await expect(sim.getByTestId('sim-leads')).toContainText(/\d/)
  })

  test('a rule can be switched on and off', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-hot_lead_priority').click()
    await openRules(page)
    const rules = page.getByTestId('rules-list')
    await expect(rules).toContainText('متوقفة')

    // On passes through the sheet (who it reaches now + a dry run); only its last button starts the rule.
    await page.getByRole('button', { name: 'تشغيل' }).first().click()
    await expect(page.getByTestId('enable-sheet')).toBeVisible()
    await expect(rules).toContainText('متوقفة')
    await page.getByTestId('enable-confirm').click()
    await expect(rules).toContainText('تعمل')
  })

  test('a sales rep is not offered the rules screen at all', async ({ page }) => {
    await signInAs(page, ALPHA.rep1.email)

    // Wait for the dashboard's own automation step to be drawn: before the numbers arrive there is no link
    // to find, which would make "no link" true of every role.
    await page.getByTestId('tab-performance').click()
    await expect(page.getByTestId('journey-automated')).toBeVisible()
    await expect(page.locator('a[href="/automation"]')).toHaveCount(0)

    // And the route itself says it is outside their role rather than showing the rules.
    await page.goto('/automation')
    await expect(page.getByTestId('route-blocked')).toHaveAttribute('data-from', '/automation')
  })

  test('counts in the list read as Arabic', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-lost_stop_chasing').click()
    await openRules(page)

    // "بلا شروط · إجراءان", never "0 شرط · 2 إجراء".
    const rules = page.getByTestId('rules-list')
    await expect(rules).toContainText('بلا شروط')
    await expect(rules).not.toContainText('0 شرط')
  })

  test('a rule is one row: its event, what it does, and the count it opens', async ({ page }) => {
    await openReady(page)
    await page.getByTestId('install-hot_lead_priority').click()
    await openRules(page)

    const card = page.locator('[data-testid^="rule-row-"]').first()
    await expect(card).toBeVisible()
    await expect(card.locator('[data-testid^="rule-why-"]')).toBeVisible()
    await expect(card.locator('[data-testid^="rule-does-"]')).toBeVisible()

    // The count is a link to exactly the list it counted, never a bare number.
    await expect(card.locator('[data-testid^="rule-match-"]')).toHaveAttribute('href', /\/leads\?rule_match=/)

    // Values are in the product's own words, never the stored key.
    await expect(card).not.toContainText(/\bhot\b/)
  })

  test('the builder saves a rule that recommends instead of acting', async ({ page }) => {
    await page.getByRole('button', { name: 'قاعدة جديدة' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByTestId('rule-name').fill('توصية من الاختبار')
    await dialog.getByTestId('rule-step-wait').click()
    await dialog.getByTestId('mode-recommend').click()
    await dialog.getByTestId('save-rule').click()

    const row = page.getByTestId('rules-list').locator('li[data-testid^="rule-row-"]', { hasText: 'توصية من الاختبار' })
    await expect(row).toContainText('توصية')
  })

  test('a project can be given its own scoring', async ({ page }) => {
    const card = page.getByTestId('scoring-card')
    await expect(card).toBeVisible()

    await card.getByTestId('scoring-whatsapp_reply').fill('25')
    await card.getByTestId('save-scoring').click()

    await expect(card).toContainText('مخصّص للمشروع')
  })
})
