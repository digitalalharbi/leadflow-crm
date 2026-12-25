import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectTeam, ProjectVisits } from './ProjectVisitsTeam'

const { mode, long } = vi.hoisted(() => ({ mode: { value: 'rows' as 'rows' | 'empty' }, long: 'اسم عضو فريق طويل جدًا يتجاوز عرض البطاقة بكثير ولا ينتهي أبدًا' }))

vi.mock('@/components/visits/VisitCard', () => ({ VisitCard: ({ visit }: { visit: { id: string } }) => <div data-testid={`visit-${visit.id}`} /> }))
vi.mock('@/features/visits', async (orig) => ({
  ...(await orig<typeof import('@/features/visits')>()),
  fetchProjectVisits: vi.fn(() => Promise.resolve({ data: mode.value === 'empty' ? [] : [{ id: 'v1' }, { id: 'v2' }], meta: {} })),
}))

const mount = (node: React.ReactNode) => render(<QueryClientProvider client={new QueryClient()}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)

describe('project visits and team tabs', () => {
  beforeEach(() => { mode.value = 'rows' })

  it('draws one card per visit of the project', async () => {
    mount(<ProjectVisits projectId="p" />)
    const grid = await screen.findByTestId('project-visits')
    expect(within(grid).getAllByTestId(/^visit-/)).toHaveLength(2)
  })

  it('a project with no visits says so and points at the visits screen', async () => {
    mode.value = 'empty'
    mount(<ProjectVisits projectId="p" />)
    const empty = await screen.findByTestId('project-visits-empty')
    expect(within(empty).getByRole('link').getAttribute('href')).toBe('/visits')
  })

  it('team cards clip a long name with the full text on hover and open that person\'s leads in this project', () => {
    mount(<ProjectTeam projectId="p" team={[{ id: 'u1', name: long }]} />)
    const card = screen.getByTestId('team-u1')
    expect(within(card).getAllByTitle(long).length).toBeGreaterThan(0)
    expect(within(card).getByRole('link').getAttribute('href')).toBe('/leads?project_id=p&assigned_to=u1')
  })

  it('an old project with no team (or none loaded) reads as open to everyone, not as an empty team', () => {
    mount(<ProjectTeam projectId="p" team={undefined} />)
    expect(screen.getByTestId('project-team-empty')).toBeTruthy()
    expect(screen.queryByTestId('project-team')).toBeNull()
  })
})
