import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { VisitsPage } from './Visits'
import { useAuth } from '@/stores/auth'

const visit = (id: string, status: string) => ({ id, status, source: 'rep', scheduled_at: null, requested_at: null, duration_minutes: 60, rescheduled_count: 0, outcome: null, location: null, moves: [], is_past: false, lead: { id: `l${id}`, full_name: `عميل ${id}`, phone: null, status: 'new' } })
const LISTS: Record<string, unknown[]> = {
  requested: [visit('a', 'requested'), visit('b', 'requested')],
  upcoming: [visit('c', 'confirmed')],
  needs_result: [],
  no_show: [visit('d', 'no_show')],
}
const summary = { buckets: { requested: 2, upcoming: 1, needs_result: 0, no_show: 1 }, funnel: { asked: 0, booked: 0, held: 0, reservation: 0 }, no_show_rate: null, attention_total: 0, attention: [] }

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: vi.fn().mockImplementation(() => Promise.resolve(summary)),
  apiGetPaginated: vi.fn().mockImplementation((_url: string, params: { bucket?: string; status?: string }) => {
    const rows = LISTS[params.status === 'no_show' ? 'no_show' : (params.bucket ?? 'requested')] ?? []

    return Promise.resolve({ data: rows, meta: { current_page: 1, last_page: 1, per_page: 20, total: rows.length } })
  }),
}))

describe('Visits', () => {
  it('draws each bucket number as the length of the list it opens', async () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['visits.view'] } as never })
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><VisitsPage /></MemoryRouter></QueryClientProvider>)

    for (const bucket of ['requested', 'upcoming', 'no_show'] as const) {
      await userEvent.click(await screen.findByTestId(`visit-bucket-${bucket}`))
      const count = Number(screen.getByTestId(`visit-bucket-count-${bucket}`).textContent?.replace(/\D/g, ''))
      await waitFor(() => expect(screen.queryAllByTestId(/^visit-[a-z]$/)).toHaveLength(count))
    }
  })
})
