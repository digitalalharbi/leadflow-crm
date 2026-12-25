import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { CompaniesPage } from './Companies'
import { useAuth } from '@/stores/auth'

const { long } = vi.hoisted(() => ({ long: 'شركة الواحة العقارية للتطوير والاستثمار والمشاريع الكبرى القابضة المحدودة' }))

vi.mock('@/features/companies', async (orig) => ({
  ...(await orig<typeof import('@/features/companies')>()),
  fetchCompanies: vi.fn().mockResolvedValue({
    restricted: false,
    companies: [
      { id: 'c1', name: long, description: null, color: '#1D5E52', is_active: true, projects_count: 2, members: [] },
      { id: 'c2', name: 'شركة بلا أرقام', description: null, color: null, is_active: true, projects_count: 0, members: [] },
    ],
    metrics: [{ id: 'c1', leads: 10, open: 6, hot: 2, won: 1, new_30d: 4, conversion_rate: 10 }],
  }),
}))
vi.mock('@/features/leads', async (orig) => ({ ...(await orig<typeof import('@/features/leads')>()), fetchAssignableUsers: vi.fn().mockResolvedValue([]) }))

function mount() {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [] } as never })
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><CompaniesPage /></MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('Companies board', () => {
  it('shows one card per company, with the portfolio ranking above them', async () => {
    mount()
    const grid = await screen.findByTestId('company-grid')
    expect(within(grid).getAllByTestId(/^company-card-/)).toHaveLength(2)
    expect(screen.getByTestId('companies-board')).toBeTruthy()
  })

  it('clips a long name and keeps the full name on hover', async () => {
    mount()
    const card = await screen.findByTestId('company-card-c1')
    expect(within(card).getByTitle(long)).toBeTruthy()
  })

  it('shows a dash, never a zero, for a company with no measured figures', async () => {
    mount()
    const card = await screen.findByTestId('company-card-c2')
    expect(card.textContent).toContain('—')
    expect(within(card).queryByText('0%')).toBeNull()
  })
})
