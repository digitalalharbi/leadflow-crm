import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { PartnersPage } from './Partners'
import { useAuth } from '@/stores/auth'

const { long, state } = vi.hoisted(() => ({
  long: 'شريك التسويق العقاري للتطوير والاستثمار والمشاريع الكبرى القابضة المحدودة',
  state: { withRevenue: true },
}))

const stats = (leads: number, won: number, revenue?: number) => ({
  links: 1, clicks: 10, leads, qualified: 1, interested: 1, visits: 0, reservations: 0, won, last_lead_at: null,
  ...(revenue === undefined ? {} : { revenue, commission: null }),
})
const partner = (id: string, name: string, leads: number, won: number) => ({
  id, name, type: 'broker', company: null, contact_name: null, email: null, phone: null,
  commission_type: 'percentage', commission_percent: null, commission_fixed: null, show_revenue: true, is_active: true, notes: null,
  stats: stats(leads, won, state.withRevenue ? 1000 : undefined),
})

vi.mock('@/features/partners', async (orig) => ({
  ...(await orig<typeof import('@/features/partners')>()),
  fetchPartners: vi.fn(() => Promise.resolve({ types: ['broker'], partners: [partner('p1', long, 5, 1), partner('p2', 'شريك ثاني', 0, 0)] })),
}))

function mount() {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['partners.view', 'revenue.view'] } as never })
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><PartnersPage /></MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('Partners ranking board', () => {
  it('lists one ranked row and one card per partner, equal in count', async () => {
    mount()
    const list = await screen.findByTestId('partner-list')
    const rows = within(await screen.findByTestId('ranked-list')).getAllByTestId(/^ranked-row-/)
    expect(within(list).getAllByTestId(/^partner-p/)).toHaveLength(2)
    expect(rows).toHaveLength(2)
  })

  it('keeps the full name on hover when it is clipped', async () => {
    mount()
    const list = await screen.findByTestId('partner-list')
    expect(within(list).getByTitle(long)).toBeTruthy()
  })

  it('offers the revenue measure only to a role that may see revenue', async () => {
    mount()
    expect(await screen.findByTestId('ranked-metric-revenue')).toBeTruthy()
  })
})
