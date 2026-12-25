import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectsPage, projectTone } from './Projects'
import { useAuth } from '@/stores/auth'

const { longName, project } = vi.hoisted(() => ({
  longName: 'مشروع الواحة السكني المتكامل للتطوير العقاري والاستثمار طويل الأمد',
  project: (id: string, name: string) => ({ id, name, developer_name: null, location: null, starting_price: null, status: 'active', notes: null, created_at: '2026-01-01' }),
}))

vi.mock('@/features/leads', async (orig) => ({
  ...(await orig<typeof import('@/features/leads')>()),
  fetchProjectsWithMetrics: vi.fn().mockResolvedValue({
    projects: [project('a', longName), project('b', 'مشروع ثاني')],
    metrics: [{ id: 'a', leads: 12, qualified: 5, appointments: 2, won: 1, qualification_rate: 42, hot: 3, awaiting_contact: 2, trend: [1, 2, 3] }],
  }),
  fetchAssignableUsers: vi.fn().mockResolvedValue([]),
}))
vi.mock('@/features/companies', async (orig) => ({
  ...(await orig<typeof import('@/features/companies')>()),
  useCompanies: () => ({ data: { companies: [], metrics: [], restricted: false } }),
}))

function mount() {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [] } as never })
  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ProjectsPage /></MemoryRouter></QueryClientProvider>)
}

describe('Projects board', () => {
  it('draws one card per project, and ranks only the projects that have measured figures', async () => {
    mount()
    const grid = await screen.findByTestId('projects-grid')
    expect(within(grid).getAllByTestId('project-card')).toHaveLength(2)
    expect(within(await screen.findByTestId('ranked-list')).getAllByTestId(/^ranked-row-/)).toHaveLength(1)
  })

  it('the lead count on a card is the link into that project\'s own lead list', async () => {
    mount()
    const cards = await screen.findAllByTestId('project-card')
    const link = within(cards[0]).getByTestId('project-leads')
    expect(link.getAttribute('href')).toContain('project_id=a')
    expect(link.textContent).toContain('12')
  })

  it('keeps the full name on hover, and shows a dash instead of zero for a project with no measured figures', async () => {
    mount()
    const cards = await screen.findAllByTestId('project-card')
    expect(within(cards[0]).getByTitle(longName)).toBeTruthy()
    expect(cards[1].textContent).toContain('—')
  })

  it('lists the projects as rows of one list, each row opening its project and carrying its own attention', async () => {
    mount()
    const grid = await screen.findByTestId('projects-grid')
    expect(grid.tagName).toBe('UL')
    const rows = within(grid).getAllByTestId('project-card')
    expect(rows[0].tagName).toBe('LI')
    expect(rows[0].querySelector('a[href="/projects/a"]')).toBeTruthy()
    expect(within(rows[0]).getByTestId('project-attention')).toBeTruthy()
  })

  it('colours a row from what was measured: unmeasured and silent projects are grey, never green', () => {
    const base = { id: 'a', leads: 5, qualified: 1, appointments: 0, won: 0, qualification_rate: 20 }
    expect(projectTone('active', undefined)).toBe('neutral')
    expect(projectTone('active', { ...base, trend: [0, 0, 0] })).toBe('neutral')
    expect(projectTone('active', { ...base })).toBe('neutral')
    expect(projectTone('active', { ...base, trend: [0, 2, 0] })).toBe('good')
    expect(projectTone('active', { ...base, trend: [1], hot: 1 })).toBe('warn')
    expect(projectTone('active', { ...base, trend: [1], awaiting_contact: 2 })).toBe('bad')
    expect(projectTone('paused', { ...base, trend: [3] })).toBe('neutral')
  })
})
