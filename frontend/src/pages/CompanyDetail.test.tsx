import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { CompanyDetailPage } from './CompanyDetail'
import { fetchCompanyProjects } from '@/features/companies'
import { ApiError } from '@/lib/api'

vi.mock('@/features/companies', async (orig) => ({ ...(await orig<typeof import('@/features/companies')>()), fetchCompanyProjects: vi.fn() }))

const mount = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <MemoryRouter initialEntries={['/companies/c1']}><Routes><Route path="/companies/:id" element={<CompanyDetailPage />} /></Routes></MemoryRouter>
  </QueryClientProvider>,
)

describe('Company detail', () => {
  it('shows its projects with their own numbers; no leads is a dash, never zero', async () => {
    vi.mocked(fetchCompanyProjects).mockResolvedValue({
      company: { id: 'c1', name: 'شركة قديمة', description: null, color: null, is_active: true } as never,
      projects: [
        { id: 'p1', name: 'مشروع بلا عملاء', status: 'active', location: null, leads: 0, open: 0, hot: 0, won: 0, new_30d: 0, conversion_rate: null },
        { id: 'p2', name: 'مشروع كبير', status: 'active', location: 'الرياض', leads: 12000, open: 9000, hot: 40, won: 800, new_30d: 90, conversion_rate: 6.7 },
      ],
    })
    mount()
    expect(await screen.findByTestId('company-project-p1')).toBeTruthy()
    expect(screen.getByTestId('company-project-p2').textContent).toContain('الرياض')
    expect(screen.getByTestId('company-project-p1').textContent).toContain('—')
    expect(screen.getByTestId('company-enter')).toBeTruthy()
  })

  it('says so when the company has no projects, and when it is not found', async () => {
    vi.mocked(fetchCompanyProjects).mockResolvedValueOnce({ company: { id: 'c1', name: 'فارغة' } as never, projects: [] })
    const first = mount()
    expect(await screen.findByText('ما فيها مشاريع')).toBeTruthy()
    first.unmount()
    vi.mocked(fetchCompanyProjects).mockRejectedValueOnce(new ApiError('nf', 404))
    mount()
    expect(await screen.findByTestId('error-back')).toBeTruthy()
  })
})
