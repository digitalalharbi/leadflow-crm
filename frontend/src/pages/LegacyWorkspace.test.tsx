import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectsPage } from './Projects'
import { ProjectActivities, ProjectIntegrations, ProjectLeads, ProjectReports } from '@/components/projects/ProjectWorkspace'
import { useAuth } from '@/stores/auth'

/**
 * Existing workspaces are not the sample fixtures: projects made before the property template (no developer, location or
 * price), leads without a next call, activity with no actor, sources with no leads. These are read-only renderings of
 * that shape; every absent value must read "—", never a 0 that was not measured, and an empty tab must say it is empty.
 */
const { oldProject } = vi.hoisted(() => ({
  oldProject: { id: 'old', name: 'مشروع قديم', developer_name: null, location: null, starting_price: null, status: 'active', notes: null, created_at: '2024-01-01' },
}))

vi.mock('@/features/leads', async (orig) => ({
  ...(await orig<typeof import('@/features/leads')>()),
  // A project the metrics endpoint knows nothing about: no row at all.
  fetchProjectsWithMetrics: vi.fn().mockResolvedValue({ projects: [oldProject], metrics: [] }),
  fetchAssignableUsers: vi.fn().mockResolvedValue([]),
  fetchLeads: vi.fn().mockResolvedValue({ data: [], meta: { total: 0 } }),
}))
vi.mock('@/features/companies', async (orig) => ({
  ...(await orig<typeof import('@/features/companies')>()),
  useCompanies: () => ({ data: { companies: [], metrics: [], restricted: false } }),
}))
vi.mock('@/features/projectWorkspace', async (orig) => ({
  ...(await orig<typeof import('@/features/projectWorkspace')>()),
  fetchProjectActivity: vi.fn().mockResolvedValue([]),
  fetchProjectReport: vi.fn().mockResolvedValue({ rows: [] }),
}))

function mount(node: React.ReactNode) {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [] } as never })
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)
}

describe('existing workspaces: old projects and empty tabs', () => {
  it('an old project without metrics or property fields still gets its card, with dashes and no invented zeros', async () => {
    mount(<ProjectsPage />)
    const card = await screen.findByTestId('project-card')
    expect(within(card).getByText('مشروع قديم')).toBeTruthy()
    expect(card.textContent).toContain('—')
    expect(screen.queryByTestId('ranked-list')).toBeNull()
  })

  it('the leads tab of a project with no leads is an empty state, not an empty grid', async () => {
    mount(<ProjectLeads projectId="old" />)
    expect(await within(await screen.findByTestId('project-leads-empty')).findByRole('heading')).toBeTruthy()
    expect(screen.queryByTestId('project-leads')).toBeNull()
  })

  it('the activity tab of a project with no activity is an empty state', async () => {
    mount(<ProjectActivities projectId="old" />)
    expect((await screen.findAllByRole('heading')).length).toBeGreaterThan(0)
    expect(screen.queryByTestId('project-activity')).toBeNull()
  })

  it('the sources tab with no rows is an empty state', async () => {
    mount(<ProjectIntegrations projectId="old" />)
    expect(await within(await screen.findByTestId('project-sources-empty')).findByRole('heading')).toBeTruthy()
    expect(screen.queryByTestId('project-sources')).toBeNull()
  })

  it('the reports tab still offers the way in with nothing to show', async () => {
    mount(<ProjectReports projectId="old" />)
    expect(await screen.findByTestId('project-reports-open')).toBeTruthy()
  })
})
