import { describe, expect, it, beforeEach, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { RuleEditor } from './RuleEditor'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import { SCHEDULE_TRIGGER, type AutomationSchema } from '@/features/automation'

vi.mock('@/features/leads', () => ({
  fetchLostReasons: vi.fn().mockResolvedValue([{ id: 'r-1', label: 'السعر' }]),
  fetchAssignableUsers: vi.fn().mockResolvedValue([
    { id: 'u-1', name: 'نورة', role: 'sales' },
    { id: 'u-2', name: 'سعد', role: 'sales' },
  ]),
}))

/**
 * The condition value, which is the one input a manager cannot guess.
 *
 * `last_outcome` matches on internal strings — `no_answer`, `meeting_booked`.
 * A free text box asks somebody to spell one from memory, and a rule written as
 * "لم يرد" saves, runs, matches nothing and reports no error: every screen says
 * it is fine, so there is nothing to debug from.
 */
const schema: AutomationSchema = {
  triggers: ['lead.outcome_recorded', 'lead.created', SCHEDULE_TRIGGER],
  fields: ['last_outcome', 'city'],
  operators: ['equals', 'in'],
  condition_matches: ['all', 'any'],
  actions: ['assign', 'add_tag'],
  stages: ['new', 'contacted'],
  field_values: { last_outcome: ['interested', 'no_answer'] },
}

function render(onSave = vi.fn()) {
  renderWithProviders(
    <RuleEditor rule={null} schema={schema} saving={false} onCancel={vi.fn()} onSave={onSave} />,
  )

  return onSave
}

describe('RuleEditor', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
  })

  it('offers a field with known values as a picker rather than a text box', async () => {
    const user = userEvent.setup()
    render()

    // The editor shows one named step at a time; the condition step is where the picker lives.
    await user.click(screen.getByTestId('rule-step-condition'))
    await user.click(screen.getByTestId('add-condition'))

    expect(screen.queryByRole('combobox')).not.toBeInTheDocument()
    await user.click(screen.getByTestId('condition-value-trigger'))
    expect(screen.getByRole('option', { name: 'لم يرد' })).toBeInTheDocument()
  })

  it('searches a long list and takes the first match on Enter', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('rule-trigger-trigger'))
    await user.click(screen.getByTestId(`rule-trigger-option-${SCHEDULE_TRIGGER}`))
    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('schedule-frequency-daily'))
    await user.click(screen.getByTestId('schedule-hour-trigger'))
    await user.type(screen.getByTestId('schedule-hour-search'), '17{Enter}')
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ schedule: expect.objectContaining({ hour: 17 }) }))
  })

  /**
   * A select has no empty option, so a condition nobody touched would display
   * its first value and save none — the rule then matches on `''` forever.
   */
  it('saves the value it is showing even when nobody touches it', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.click(screen.getByTestId('add-condition'))
    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(
      expect.objectContaining({
        conditions: [{ field: 'last_outcome', operator: 'equals', value: 'interested' }],
      }),
    )
  })

  /** The old value belongs to the old field, and carrying it over is worse than
   *  losing it: the rule would hold an outcome while naming a city. */
  it('drops the value when the field changes to one with no list', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('condition-field-trigger'))
    await user.click(screen.getByTestId('condition-field-option-city'))

    expect(screen.getByLabelText('القيمة').tagName).toBe('INPUT')

    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(
      expect.objectContaining({
        conditions: [{ field: 'city', operator: 'equals', value: '' }],
      }),
    )
  })

  /**
   * The toggle appears only once there are two conditions: with one it is a
   * choice between two identical outcomes, and a control that changes nothing
   * is still a thing somebody has to stop and read.
   */
  it('offers no match toggle until there are two conditions', async () => {
    const user = userEvent.setup()
    render()

    await user.click(screen.getByTestId('add-condition'))
    expect(screen.queryByTestId('condition-match')).not.toBeInTheDocument()

    await user.click(screen.getByTestId('add-condition'))
    expect(screen.getByTestId('condition-match')).toBeInTheDocument()
  })

  it('saves a rule that needs only one of its conditions', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('condition-match-any'))
    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ condition_match: 'any' }))
  })

  /** Every rule written before the toggle existed means what it always meant. */
  it('sends all when nobody chose', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.click(screen.getByTestId('add-condition'))
    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ condition_match: 'all' }))
  })

  /**
   * Every action happened the instant the rule ran, which left the most
   * ordinary sequence in the business unwritable: "if nobody has replied in two
   * days, send a WhatsApp".
   */
  it('lets an action be asked for later', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('action-delay-0-2880'))
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(
      expect.objectContaining({
        actions: [expect.objectContaining({ delay_minutes: 2880 })],
      }),
    )
  })

  /** Blank means now, so every rule already written means what it meant. */
  it('sends no delay when nobody asked for one', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(screen.getByTestId('save-rule'))

    const saved = onSave.mock.calls[0][0] as { actions: Array<Record<string, unknown>> }
    expect(saved.actions[0].delay_minutes).toBeUndefined()
  })

  /**
   * The executor has always supported naming a rep, and nothing could say one:
   * the builder offered a single strategy and the API dropped the parameters.
   * So "every lead from this campaign goes to نورة" could not be written.
   */
  it('names a rep when the rule assigns to a specific person', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(await screen.findByTestId('action-strategy-specific'))

    // Seeded rather than left empty: a select has no blank option, so an
    // untouched rule would display a rep and save none.
    expect(await screen.findByTestId('action-assignee-trigger')).toHaveTextContent('نورة')

    await user.click(screen.getByTestId('action-assignee-trigger'))
    await user.click(screen.getByTestId('action-assignee-option-u-2'))
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(
      expect.objectContaining({
        actions: [expect.objectContaining({ type: 'assign', strategy: 'specific', user_id: 'u-2' })],
      }),
    )
  })

  /** The rep belongs to "a specific person" and must not ride along elsewhere. */
  it('drops the rep when the rule goes back to least busy', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'قاعدة')
    await user.click(await screen.findByTestId('action-strategy-specific'))
    await user.click(screen.getByTestId('action-strategy-round_robin'))
    await user.click(screen.getByTestId('save-rule'))

    const saved = onSave.mock.calls[0][0] as { actions: Array<Record<string, unknown>> }
    expect(saved.actions[0].user_id).toBeUndefined()
  })

  /** `in` takes several values, so it keeps the text box and its hint. */
  it('keeps a text box for an operator that takes a list', async () => {
    const user = userEvent.setup()
    render()

    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('condition-operator-in'))

    // The hint rides along in the accessible name, so match on the label text.
    expect(screen.getByLabelText(/القيمة/).tagName).toBe('INPUT')
    expect(screen.getByText('افصل بينها بفاصلة')).toBeInTheDocument()
  })

  it('saves a bracket of conditions with its own all/any, and an otherwise branch', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'فرعان')
    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('add-condition-group'))
    expect(screen.getAllByTestId('condition-row')).toHaveLength(3)
    await user.click(screen.getByTestId('condition-group-match-all'))
    await user.click(screen.getByTestId('add-else-action'))
    await user.click(screen.getByTestId('save-rule'))

    const payload = onSave.mock.calls[0][0]
    expect(payload.conditions).toHaveLength(2)
    expect(payload.conditions[1]).toMatchObject({ group: 'all' })
    expect(payload.conditions[1].conditions).toHaveLength(2)
    expect(payload.else_actions).toEqual([expect.objectContaining({ type: 'assign' })])
  })

  it('opens a bracket left with one condition into that condition', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'x')
    await user.click(screen.getByTestId('add-condition-group'))
    await user.click(screen.getAllByLabelText('حذف الشرط')[0])
    expect(screen.queryByTestId('condition-group')).toBeNull()
    await user.click(screen.getByTestId('save-rule'))
    expect(onSave.mock.calls[0][0].conditions[0]).toHaveProperty('field')
  })

  /** The schedule is chosen by tapping options: how often, then the day. Nothing is picked from a list. */
  it('saves a weekly schedule chosen with chips', async () => {
    const user = userEvent.setup()
    const onSave = render()

    await user.type(screen.getByTestId('rule-name'), 'أسبوعية')
    await user.click(screen.getByTestId('rule-trigger-trigger'))
    await user.click(screen.getByTestId(`rule-trigger-option-${SCHEDULE_TRIGGER}`))
    await user.click(screen.getByTestId('add-condition'))
    await user.click(screen.getByTestId('schedule-frequency-weekly'))
    await user.click(screen.getByTestId('schedule-weekday-5'))
    await user.click(screen.getByTestId('save-rule'))

    expect(onSave).toHaveBeenCalledWith(
      expect.objectContaining({ schedule: expect.objectContaining({ frequency: 'weekly', weekday: 5 }) }),
    )
  })
})

/**
 * The flow view draws the same rule as connected cards. It edits the same state,
 * so what it saves must be exactly what the form would have saved.
 */
async function openFlow(user: ReturnType<typeof userEvent.setup>, onSave = vi.fn()) {
  render(onSave)
  await user.type(screen.getByTestId('rule-name'), 'قاعدة')
  await user.click(screen.getByTestId('rule-view-flow'))
  return onSave
}

describe('RuleEditor flow view', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
  })


  it('adds, reorders and removes action steps with chips', async () => {
    const user = userEvent.setup()
    await openFlow(user)

    const initial = screen.queryAllByTestId(/^flow-action-step-\d+$/).length
    await user.click(screen.getByTestId('flow-add-action'))
    await user.click(screen.getByTestId('flow-add-action'))
    const before = initial + 2
    expect(screen.getAllByTestId(/^flow-action-step-\d+$/)).toHaveLength(before)
    expect(screen.getByTestId('flow-action-step-1')).toBeInTheDocument()

    await user.click(screen.getByTestId('flow-action-open-1'))
    await user.click(screen.getByTestId('flow-action-type-1-add_tag'))
    expect(screen.getByTestId('flow-action-open-1')).toHaveTextContent('2.')
    await user.click(screen.getByTestId('flow-action-up-1'))
    await user.click(screen.getByTestId('flow-action-remove-0'))

    expect(screen.getAllByTestId(/^flow-action-step-\d+$/)).toHaveLength(before - 1)
  })

  it('saves the same payload as the form', async () => {
    const user = userEvent.setup()
    const onSave = await openFlow(user)

    await user.click(screen.getByTestId('flow-add-condition'))
    await user.click(screen.getByTestId('flow-add-action'))
    await user.click(screen.getByTestId('save-rule'))

    const fromFlow = onSave.mock.calls[0][0]

    const formSave = vi.fn()
    const { unmount } = renderWithProviders(
      <RuleEditor rule={null} schema={schema} saving={false} onCancel={vi.fn()} onSave={formSave} />,
    )
    // the second render shares the document; use the last copy of each control
    const names = screen.getAllByTestId('rule-name')
    await user.type(names[names.length - 1], 'قاعدة')
    const adds = screen.getAllByTestId('add-condition')
    await user.click(adds[adds.length - 1])
    const addActions = screen.getAllByTestId('add-action')
    await user.click(addActions[addActions.length - 1])
    const saves = screen.getAllByTestId('save-rule')
    await user.click(saves[saves.length - 1])
    unmount()

    expect(formSave).toHaveBeenCalled()
    expect(fromFlow).toEqual(formSave.mock.calls[0][0])
  })
})
