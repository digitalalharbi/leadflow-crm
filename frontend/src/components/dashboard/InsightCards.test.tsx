import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { InsightCards } from './InsightCards'
import { useAuth } from '@/stores/auth'

vi.mock('@/features/insights', async (orig) => ({
  ...(await orig<typeof import('@/features/insights')>()),
  fetchInsights: async () => ({
    cards: [],
    anomalies: [
      { id: 'a1', kind: 'lead_spike', severity: 'critical', subject: null, observed: 71, expected: 20 },
      { id: 'a2', kind: 'cpl_spike', severity: 'warning', subject: 'حملة طويلة الاسم جدًا جدًا جدًا', observed: 90, expected: 50 },
    ],
  }),
}))

describe('Anomaly cards (what happened, then the decision)', () => {
  it('each anomaly is a card with observed / expected and a decision in the severity tone', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager' } as never })
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><InsightCards /></MemoryRouter></QueryClientProvider>)

    const critical = await screen.findByTestId('anomaly-lead_spike')
    expect(critical.getAttribute('data-severity')).toBe('critical')
    expect(critical.getAttribute('data-tone')).toBe('bad')
    expect(critical.textContent).toContain('71 / 20')
    expect(within(critical).getByTestId('dismiss-lead_spike')).toBeTruthy()
    expect(screen.getByTestId('anomaly-cpl_spike').getAttribute('data-tone')).toBe('warn')
    expect(screen.getAllByTitle(/حملة طويلة/).length).toBeGreaterThan(0)
  })
})
