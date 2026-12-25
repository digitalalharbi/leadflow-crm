import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { RuleStepRail, ruleStepStates } from './RuleStepRail'
import { renderWithProviders } from '@/test/utils'

describe('RuleStepRail', () => {
  it('reads each step from the draft: the event is always there, a scheduled rule needs a condition, an action is required', () => {
    const empty = ruleStepStates({ conditions: 0, actions: 0, delayed: 0, elseActions: 0, scheduled: false })
    expect(empty.event.state).toBe('done')
    expect(empty.condition.state).toBe('optional')
    expect(empty.action.state).toBe('todo')
    expect(empty.wait.state).toBe('optional')
    expect(ruleStepStates({ conditions: 0, actions: 1, delayed: 0, elseActions: 0, scheduled: true }).condition.state).toBe('todo')
    const full = ruleStepStates({ conditions: 2, actions: 3, delayed: 1, elseActions: 1, scheduled: false })
    expect(full.condition).toEqual({ state: 'done', count: 2 })
    expect(full.wait).toEqual({ state: 'done', count: 2 })
  })

  it('shows a dash for an optional step with nothing and jumps to the chosen step', async () => {
    const onJump = vi.fn()
    renderWithProviders(<RuleStepRail draft={{ conditions: 0, actions: 1, delayed: 0, elseActions: 0, scheduled: false }} onJump={onJump} />)
    expect(screen.getByTestId('rule-step-condition').textContent).toContain('—')
    expect(screen.getByTestId('rule-step-action')).toHaveAttribute('data-state', 'done')
    await userEvent.click(screen.getByTestId('rule-step-action'))
    expect(onJump).toHaveBeenCalledWith('action')
  })
})

describe('RuleStepRail current step', () => {
  it('marks the step being shown', () => {
    renderWithProviders(<RuleStepRail active="condition" draft={{ conditions: 0, actions: 1, delayed: 0, elseActions: 0, scheduled: false }} onJump={() => {}} />)
    expect(screen.getByTestId('rule-step-condition')).toHaveAttribute('aria-current', 'step')
    expect(screen.getByTestId('rule-step-action')).not.toHaveAttribute('aria-current')
  })
})
