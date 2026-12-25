import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, render, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { ApiError } from '@/lib/api'
import { QueryPanel, STALL_MS } from './QueryPanel'
import { AutomationBoard } from './AutomationBoard'
import { healthTone } from '@/components/dashboard/OperationsHome'
import type { AutomationSummary } from '@/features/automation'

const base = { data: undefined, isLoading: false, isError: false, error: null, refetch: vi.fn() }

describe('QueryPanel', () => {
  beforeEach(async () => {
    vi.useFakeTimers()
    await i18n.changeLanguage('en')
  })
  afterEach(() => vi.useRealTimers())

  it('shows the data once it has arrived', () => {
    render(<QueryPanel query={{ ...base, data: 5 }}>{(n) => <p>value {n}</p>}</QueryPanel>)
    expect(screen.getByText('value 5')).toBeTruthy()
  })

  it('shows an error with a retry when the request fails, never a permanent skeleton', () => {
    render(
      <QueryPanel testId="p" query={{ ...base, isError: true, error: new ApiError('boom', 500) }}>
        {() => null}
      </QueryPanel>,
    )
    expect(screen.getByTestId('p-error')).toBeTruthy()
  })

  it('calls a request that never answers slow, and offers a retry', () => {
    render(
      <QueryPanel testId="p" query={{ ...base, isLoading: true }}>
        {() => null}
      </QueryPanel>,
    )
    expect(screen.queryByTestId('p-error')).toBeNull()
    act(() => {
      vi.advanceTimersByTime(STALL_MS + 100)
    })
    expect(screen.getByTestId('p-error')).toBeTruthy()
  })
})

describe('honest numbers', () => {
  it('shows a dash, not zero, when there is nothing to estimate', async () => {
    await i18n.changeLanguage('en')
    const card = { value: 0, previous: 0, change: 0 }
    const data: AutomationSummary = {
      days: 7,
      cards: { all_actions: card, auto_contacted: card, follow_ups: card, qualified: card, appointments: card, needs_human: card, failed: card, inactive_rules: card },
      success_rate: null,
      qualification: {},
      follow_up_trend: [],
      human_vs_automated: [],
      funnel: [],
      workload: { share: null, automated: 0, human: 0, estimated_minutes: null, estimated_actions: 0, estimate: true },
    }
    render(<AutomationBoard data={data} onDrill={() => {}} days={7} onDays={() => {}} />)
    expect(screen.getByTestId('workload-share').textContent).toBe('—')
    expect(screen.getByTestId('workload-minutes').textContent).toBe('—')
  })

  it('never reads green while anything failed', () => {
    expect(healthTone(100, 3)).toBe('warn')
    expect(healthTone(40, 0)).toBe('bad')
    expect(healthTone(null, 5)).toBe('bad')
    expect(healthTone(100, 0)).toBe('good')
  })
})
