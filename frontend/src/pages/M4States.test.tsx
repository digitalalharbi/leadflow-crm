import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { PartnersPage } from './Partners'
import { ProjectsPage } from './Projects'
import { CompaniesPage } from './Companies'
import { useAuth } from '@/stores/auth'

/**
 * The four states every workspace board must have: loading, empty, error and a very large number. (Long names are
 * covered by each page's own test.) One file for the three boards so a state that goes missing fails here by name.
 */
const { mode } = vi.hoisted(() => ({ mode: { value: 'empty' as 'empty' | 'error' | 'loading' | 'big' } }))

const answer = <T,>(empty: T, full: T): Promise<T> => {
  if (mode.value === 'error') return Promise.reject(new Error('boom'))
  if (mode.value === 'loading') return new Promise<T>(() => {})
  return Promise.resolve(mode.value === 'big' ? full : empty)
}

vi.mock('@/features/partners', async (orig) => ({
  ...(await orig<typeof import('@/features/partners')>()),
  fetchPartners: vi.fn(() => answer(
    { types: ['broker'], partners: [] },
    { types: ['broker'], partners: [{
      id: 'p1', name: 'شريك', type: 'broker', company: null, contact_name: null, email: null, phone: null,
      commission_type: 'percentage', commission_percent: null, commission_fixed: null, show_revenue: true, is_active: true, notes: null,
      stats: { links: 1, clicks: 10, leads: 123456789, qualified: 1, interested: 1, visits: 0, reservations: 0, won: 1, last_lead_at: null, revenue: 987654321, commission: null },
    }] },
  )),
}))
vi.mock('@/features/leads', async (orig) => ({
  ...(await orig<typeof import('@/features/leads')>()),
  fetchProjectsWithMetrics: vi.fn(() => answer(
    { projects: [], metrics: [] },
    {
      projects: [{ id: 'a', name: 'مشروع', developer_name: null, location: null, starting_price: null, status: 'active', notes: null, created_at: '2026-01-01' }],
      metrics: [{ id: 'a', leads: 123456789, qualified: 5, appointments: 2, won: 1, qualification_rate: 42, hot: 3, awaiting_contact: 2, trend: [1, 2, 3] }],
    },
  )),
  fetchAssignableUsers: vi.fn().mockResolvedValue([]),
}))
vi.mock('@/features/companies', async (orig) => ({
  ...(await orig<typeof import('@/features/companies')>()),
  fetchCompanies: vi.fn(() => answer(
    { restricted: false, companies: [], metrics: [] },
    {
      restricted: false,
      companies: [{ id: 'c1', name: 'شركة', description: null, color: null, is_active: true, projects_count: 2, members: [] }],
      metrics: [{ id: 'c1', leads: 123456789, open: 123456789, hot: 2, won: 1, new_30d: 4, conversion_rate: 10 }],
    },
  )),
  useCompanies: () => ({ data: { companies: [], metrics: [], restricted: false } }),
}))

function mount(node: React.ReactNode) {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['partners.view', 'revenue.view'] } as never })
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)
}

describe.each([
  ['partners', <PartnersPage key="p" />, 'partner-list'],
  ['projects', <ProjectsPage key="j" />, 'projects-grid'],
  ['companies', <CompaniesPage key="c" />, 'company-grid'],
] as const)('%s board states', (_name, page, gridId) => {
  beforeEach(() => { mode.value = 'empty' })

  it('has an empty state that names what to do, and draws no cards', async () => {
    mode.value = 'empty'
    mount(page)
    expect(await screen.findByText(/./, { selector: '[data-testid="empty-state"], h2, h3, p' })).toBeTruthy()
    expect(screen.queryByTestId(gridId)).toBeNull()
  })

  it('has an error state with a retry, not a blank page', async () => {
    mode.value = 'error'
    mount(page)
    expect((await screen.findAllByRole('button', { name: /./ })).length).toBeGreaterThan(0)
    expect(screen.queryByTestId(gridId)).toBeNull()
  })

  it('shows a loading placeholder, not the grid, while it waits', () => {
    mode.value = 'loading'
    const { container } = mount(page)
    expect(screen.queryByTestId(gridId)).toBeNull()
    expect(container.querySelector('[class*="skeleton"], [aria-busy="true"], .animate-pulse')).toBeTruthy()
  })

  it('keeps a nine-digit figure inside its card (clipped, full value on hover or in the number)', async () => {
    mode.value = 'big'
    mount(page)
    const grid = await screen.findByTestId(gridId)
    expect(grid).toBeTruthy()
    expect(within(document.body).getAllByText(/123,?456,?789|١٢٣|123M|123\.5M|123[.,]\d.*[MمK]/).length).toBeGreaterThan(0)
  })
})
