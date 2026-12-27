import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { PeriodStrip } from './PeriodStrip'

const fetchLeadPeriods = vi.fn()
vi.mock('@/features/periods', () => ({ fetchLeadPeriods: () => fetchLeadPeriods() }))
vi.mock('@/stores/auth', () => ({ useAuth: (sel: (s: unknown) => unknown) => sel({ user: { role: 'admin' } }), can: { viewReports: () => true } }))
vi.mock('@/lib/permissions', () => ({ isExternal: () => false }))

describe('PeriodStrip', () => {
  it('links each period to its list and shows a dash, not 0, when there is no start', async () => {
    fetchLeadPeriods.mockResolvedValue([
      { key: 'today', from: '2026-12-27', to: '2026-12-27', count: 4, href: '/leads?day_from=2026-12-27&day_to=2026-12-27' },
      { key: 'since_launch', from: null, to: null, count: null, href: null },
    ])
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><PeriodStrip /></MemoryRouter></QueryClientProvider>)

    const today = await screen.findByTestId('period-today')
    expect(today.getAttribute('href')).toContain('day_from=2026-12-27')
    expect(today.textContent).toContain('4')
    const since = screen.getByTestId('period-since_launch')
    expect(since.textContent).toContain('—')
    expect(since.getAttribute('href')).toBeNull()
  })
})
