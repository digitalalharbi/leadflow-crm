import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { VisitsNow } from './VisitsNow'
import { VisitCard } from './VisitCard'
import type { Visit, VisitsSummary } from '@/features/visits'

const summary = (over: Partial<VisitsSummary> = {}): VisitsSummary => ({
  buckets: { requested: 120, upcoming: 40, needs_result: 9, no_show: 3 },
  funnel: { asked: 300, booked: 180, held: 90, reservation: 12 },
  no_show_rate: 25,
  attention_total: 131,
  attention: [
    { id: 'a1', kind: 'unanswered', hours: 80, lead: { id: 'l1', name: 'عميل ١' } },
    { id: 'a2', kind: 'no_result', hours: 30, lead: { id: 'l2', name: 'عميل ٢' } },
  ],
  ...over,
})

const show = (ui: React.ReactElement) => render(<QueryClientProvider client={new QueryClient()}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>)

describe('visits that need someone now', () => {
  it('shows the server totals, not the five cards it was sent', () => {
    show(<VisitsNow summary={summary()} onPick={() => {}} />)
    expect(screen.getByTestId('visits-attention-total')).toHaveTextContent('131')
    expect(screen.getByTestId('visits-funnel-asked')).toHaveTextContent('300')
    expect(screen.getByTestId('visits-no-show-rate')).toHaveTextContent('25')
    expect(screen.getAllByTestId(/^visits-attention-a/)).toHaveLength(2)
  })

  it('opens the list a card belongs to', () => {
    const onPick = vi.fn()
    show(<VisitsNow summary={summary()} onPick={onPick} />)
    fireEvent.click(screen.getByTestId('visits-attention-pick-no_result'))
    expect(onPick).toHaveBeenCalledWith('needs_result')
  })

  it('puts holds that lapse within a day in front, and opens the reservations', () => {
    const onHolds = vi.fn()
    show(<VisitsNow summary={summary({ holds: { open: 9, expiring: 4 } })} onPick={() => {}} onHolds={onHolds} />)
    expect(screen.getByTestId('visits-holds-expiring')).toHaveTextContent('4')
    fireEvent.click(screen.getByTestId('visits-holds-open'))
    expect(onHolds).toHaveBeenCalled()
  })

  it('draws no holds card for an answer without holds, nor when none lapse', () => {
    show(<VisitsNow summary={summary({ holds: { open: 9, expiring: 0 } })} onPick={() => {}} />)
    expect(screen.queryByTestId('visits-holds-expiring')).toBeNull()
  })

  it('keeps an unmeasured rate as a dash and renders nothing without a summary', () => {
    const { rerender } = show(<VisitsNow summary={summary({ no_show_rate: null })} onPick={() => {}} />)
    expect(screen.getByTestId('visits-no-show-rate')).toHaveTextContent('—')
    rerender(<QueryClientProvider client={new QueryClient()}><MemoryRouter><VisitsNow summary={undefined} onPick={() => {}} /></MemoryRouter></QueryClientProvider>)
    expect(screen.queryByTestId('visits-now')).toBeNull()
  })

  it('draws an old visit with no lead, no moves and no time without breaking', () => {
    const old = { id: 'v1', status: 'completed', source: 'rep', scheduled_at: null, requested_at: null, duration_minutes: 60, rescheduled_count: 0, outcome: null, location: null, moves: [], is_past: true } as unknown as Visit
    show(<ul><VisitCard visit={old} /></ul>)
    const card = screen.getByTestId('visit-v1')
    expect(card).toHaveAttribute('data-status', 'completed')
    expect(card).toHaveAttribute('data-tone', 'warn')
    expect(screen.getByTestId('visit-result')).toBeInTheDocument()
  })
})
