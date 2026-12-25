import { fireEvent, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import type { AutomationSummary } from '@/features/automation'
import { AutomationBoard } from './AutomationBoard'

const card = (value: number, previous: number | null) => ({ value, previous, change: null })
const data: AutomationSummary = {
  days: 7,
  cards: {
    all_actions: card(30, 20), auto_contacted: card(10, 10), follow_ups: card(5, null), qualified: card(4, 2),
    appointments: card(1, 1), needs_human: card(6, 3), failed: card(2, 1), inactive_rules: card(3, null),
  },
  success_rate: 93,
  qualification: { qualified: 4 },
  follow_up_trend: [{ date: '2026-12-20', value: 2 }],
  human_vs_automated: [{ date: '2026-12-20', automated: 3, human: 1 }],
  funnel: [{ key: 'received', count: 10 }],
}

describe('AutomationBoard', () => {
  it('drills each number into the rows behind it', () => {
    const onDrill = vi.fn()
    renderWithProviders(<AutomationBoard data={data} onDrill={onDrill} days={7} onDays={() => {}} />)
    fireEvent.click(screen.getByTestId('card-failed'))
    expect(onDrill).toHaveBeenCalledWith('failed')
    fireEvent.click(screen.getByTestId('card-inactive_rules'))
    expect(onDrill).toHaveBeenCalledWith('rules')
  })

  it('reads a rise in failures as bad and a rise in actions as good; no baseline is a dash', () => {
    renderWithProviders(<AutomationBoard data={data} onDrill={() => {}} days={7} onDays={() => {}} />)
    const kind = (key: string) => screen.getByTestId(`card-${key}`).querySelector('[data-testid="change-pill"]')?.getAttribute('data-kind')
    expect(kind('all_actions')).toBe('good')
    expect(kind('failed')).toBe('bad')
    expect(kind('follow_ups')).toBe('none')
  })

  it('shows the failed count beside the ring', () => {
    renderWithProviders(<AutomationBoard data={data} onDrill={() => {}} days={7} onDays={() => {}} />)
    expect(screen.getByTestId('automation-failed').textContent).toContain('2')
  })

  it('switches the one chart with chips and changes the period', () => {
    const onDays = vi.fn()
    renderWithProviders(<AutomationBoard data={data} onDrill={() => {}} days={7} onDays={onDays} activity={<div data-testid="automation-activity" />} />)
    expect(screen.getByTestId('automation-activity')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('automation-chart-chips-funnel'))
    expect(screen.getByTestId('automation-funnel')).toBeInTheDocument()
    expect(screen.queryByTestId('automation-activity')).toBeNull()
    fireEvent.click(screen.getByTestId('automation-period-30'))
    expect(onDays).toHaveBeenCalledWith(30)
  })
})
