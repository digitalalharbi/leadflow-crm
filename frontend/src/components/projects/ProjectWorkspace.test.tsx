import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectActivities, ProjectIntegrations, ProjectLeads, ProjectReports } from './ProjectWorkspace'

const { longName } = vi.hoisted(() => ({ longName: 'عميل باسم طويل جدًا يتجاوز عرض البطاقة بكثير ولا يتوقف عن الامتداد أبدًا' }))

vi.mock('@/features/leads', async (orig) => ({
  ...(await orig<typeof import('@/features/leads')>()),
  fetchLeads: vi.fn().mockResolvedValue({
    data: [
      { id: 'l1', full_name: longName, status: 'new', temperature: 'hot', next_follow_up_at: null },
      { id: 'l2', full_name: 'عميل ثاني', status: 'contacted', temperature: null, next_follow_up_at: null },
    ],
    meta: { total: 2 },
  }),
}))
vi.mock('@/features/projectWorkspace', async (orig) => ({
  ...(await orig<typeof import('@/features/projectWorkspace')>()),
  fetchProjectActivity: vi.fn().mockResolvedValue([
    { id: 'a1', type: 'note', at: new Date().toISOString(), automated: true, by: null, lead: { id: 'l9', name: 'عميل' } },
    { id: 'a2', type: 'call', at: new Date().toISOString(), automated: false, by: null, lead: null },
  ]),
  fetchProjectReport: vi.fn().mockResolvedValue({ rows: [{ key: 'meta', label: 'meta', total: 4, qualified: 1, won: 0, conversion_rate: null }, { key: 'tiktok', label: 'tiktok', total: 0, qualified: 0, won: 0, conversion_rate: 0 }] }),
}))

function mount(node: React.ReactNode) {
  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)
}

describe('Project tabs on board cards', () => {
  it('lists one card per lead, each opening its lead, with the full name on hover and a dash when nothing is due', async () => {
    mount(<ProjectLeads projectId="p1" />)
    const list = await screen.findByTestId('project-leads')
    const cards = within(list).getAllByTestId(/^project-lead-/)
    expect(cards).toHaveLength(2)
    expect(within(cards[0]).getByTitle(longName)).toBeTruthy()
    expect(within(cards[0]).getByRole('link').getAttribute('href')).toBe('/leads/l1')
    expect(cards[1].textContent).toContain('—')
  })

  it('shows a source card per platform, a dash for an unmeasured conversion and a real 0% for a measured one', async () => {
    mount(<ProjectIntegrations projectId="p1" />)
    const list = await screen.findByTestId('project-sources')
    expect(within(list).getAllByTestId(/^project-source-/)).toHaveLength(2)
    expect(screen.getByTestId('project-source-meta').textContent).toContain('—')
    expect(screen.getByTestId('project-source-tiktok').textContent).toContain('0%')
  })

  it('shows an activity card per event, a link only where a lead exists, and a dash for an unknown actor', async () => {
    mount(<ProjectActivities projectId="p1" />)
    const list = await screen.findByTestId('project-activity')
    expect(within(list).getAllByTestId(/^project-activity-/)).toHaveLength(2)
    expect(within(screen.getByTestId('project-activity-a1')).getByRole('link').getAttribute('href')).toBe('/leads/l9')
    expect(within(screen.getByTestId('project-activity-a2')).queryByRole('link')).toBeNull()
    expect(screen.getByTestId('project-activity-a2').textContent).toContain('—')
  })

  it('reports tab opens the reports from a card', async () => {
    mount(<ProjectReports projectId="p1" />)
    expect(within(await screen.findByTestId('project-reports-open')).getByRole('link').getAttribute('href')).toBe('/reports')
  })
})
