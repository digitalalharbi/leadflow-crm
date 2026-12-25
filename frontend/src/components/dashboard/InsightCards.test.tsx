import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { InsightCards } from './InsightCards'
import { useAuth } from '@/stores/auth'

vi.mock('@/features/insights', async (orig) => ({
  ...(await orig<typeof import('@/features/insights')>()),
  fetchInsights: async () => ({
    cards: [
      { key: 'holds_expiring', tone: 'warn', values: { count: 2 }, href: '/visits' },
      { key: 'best_campaign', tone: 'good', values: { name: 'حملة' }, href: null },
    ],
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

  it('fact cards: a link only where there is a place to go, a dash decision otherwise', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager' } as never })
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><InsightCards /></MemoryRouter></QueryClientProvider>)
    const list = await screen.findByTestId('insight-cards')
    expect(list.querySelectorAll('[data-testid^="insight-"][data-tone]')).toHaveLength(2)
    expect(within(screen.getByTestId('insight-holds_expiring')).getByRole('link').getAttribute('href')).toBe('/visits')
    expect(screen.getByTestId('insight-holds_expiring').getAttribute('data-tone')).toBe('warn')
    expect(within(screen.getByTestId('insight-best_campaign')).queryByRole('link')).toBeNull()
    expect(screen.getByTestId('insight-best_campaign').textContent).toContain('—')
  })
})
