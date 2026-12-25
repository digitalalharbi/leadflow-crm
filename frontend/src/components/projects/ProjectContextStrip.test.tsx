import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectContextStrip } from './ProjectWorkspace'

vi.mock('@/features/projectWorkspace', async (orig) => ({
  ...(await orig<typeof import('@/features/projectWorkspace')>()),
  fetchProjectSummary: vi.fn().mockResolvedValue({ summary: { total_leads: 12, hot_leads: null, appointments: 0, won: 3 }, funnel: [], charts: { by_platform: [] } }),
}))

describe('Project context strip', () => {
  it('links each count to the lead list it counts, scoped to the project', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><ProjectContextStrip projectId="p1" /></MemoryRouter>
      </QueryClientProvider>,
    )
    const total = await screen.findByTestId('project-context-total')
    expect(total.getAttribute('href')).toBe('/leads?project_id=p1')
    expect(screen.getByTestId('project-context-won').getAttribute('href')).toContain('status[]=won')
  })

  it('shows a dash, not a zero, for a count the server did not send', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><ProjectContextStrip projectId="p1" /></MemoryRouter>
      </QueryClientProvider>,
    )
    const hot = await screen.findByTestId('project-context-hot')
    expect(hot.textContent).toContain('—')
  })
})
