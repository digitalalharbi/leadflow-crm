import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { WorkPage } from './Work'

const lead = { id: 'l1', full_name: 'عميل تجريبي', phone: '0500000001', whatsapp: '966500000001', status: 'new', temperature: null, score: 40, is_priority: false, city: 'الرياض', created_at: new Date().toISOString(), project: null, campaign_name: null, platform: null, language: 'ar' }
const next = {
  lead,
  action: { action: 'first_contact', urgency: 'critical', reason: 'تأخر الرد' },
  remaining: 2,
  queue: [
    { id: 'q1', name: 'الأول في الصف', urgency: 'high', action: 'call', city: 'جدة', rank_reason: 'ينتظر من ساعة' },
    { id: 'q2', name: 'الثاني', urgency: null, action: null, city: null, rank_reason: null },
  ],
  timeline: [],
  signals: [],
  rank: { score: 9, reason: 'متأخر' },
}

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((url: string) => Promise.resolve(url.includes('summary') ? { open: 0, uncontacted: 0, overdue_first_contact: 0, overdue_follow_ups: 0, hot: 0 } : next)),
  apiPost: vi.fn().mockResolvedValue({}),
  apiPatch: vi.fn().mockResolvedValue({}),
}))

describe('work now', () => {
  it('draws the lead as a reason -> decision card and the queue as cards, keeping the shortcuts and the test ids', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><WorkPage /></MemoryRouter>
      </QueryClientProvider>,
    )

    const card = await screen.findByTestId('work-card')
    expect(within(card).getByTestId('work-reason').textContent).toBe('تأخر الرد')
    expect(within(card).getByTestId('work-urgency')).toBeTruthy()
    expect(screen.getByTestId('work-lead-name').textContent).toBe('عميل تجريبي')
    expect(screen.getByTestId('outcome-won')).toBeTruthy()

    // Each queued lead is a card with its reason and its move; an absent reason is a dash.
    expect(screen.getByTestId('queue-item-q1').getAttribute('data-tone')).toBe('warn')
    expect(screen.getByTestId('queue-rank-q1').textContent).toBe('ينتظر من ساعة')
    expect(screen.getByTestId('queue-rank-q2').textContent).toBe('—')
  })

  it('puts the queue and the history behind one chip row, each chip carrying the length of its list', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><WorkPage /></MemoryRouter>
      </QueryClientProvider>,
    )
    await screen.findByTestId('work-card')
    expect(screen.getByTestId('work-side-tabs-queue').textContent).toContain('2')
    expect(screen.getByTestId('work-side-tabs-queue').textContent).not.toContain('/')
    expect(screen.getByTestId('work-side-tabs-history').textContent).toContain('0')
    expect(screen.queryByTestId('queue-item-q1')).not.toBeNull()
    fireEvent.click(screen.getByTestId('work-side-tabs-history'))
    expect(screen.queryByTestId('queue-item-q1')).toBeNull()
  })
})
