import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { VisitsCalendar } from './VisitsCalendar'

const get = vi.fn()
vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: (...args: unknown[]) => get(...args),
  apiGetPaginated: (...args: unknown[]) => get(...args),
}))

const LONG = 'عبدالرحمنبنمحمدبنعبداللهبنسلطانالقحطانيالعتيبي'
const today = new Date()
const visit = { id: 'v1', status: 'confirmed', scheduled_at: today.toISOString(), requested_at: today.toISOString(), moves: [], rescheduled_count: 0, lead: { id: 'l1', full_name: LONG, phone: null }, project: { id: 'p', name: LONG }, property: null, location: null, assignee: null, outcome: null }

/**
 * jsdom has no layout, so this pins the CSS contract that keeps the calendar inside 320px: every flex/grid child may shrink
 * (`min-w-0`), the month keeps seven shrinkable columns whose cells clip, and a long name is clipped with its full text in
 * the title. The real measurement at 320/360/390 runs in `e2e/specs/visits-calendar-narrow.spec.ts`.
 */
describe('the visits calendar layout contract', () => {
  it('draws the month as seven shrinkable columns whose cells clip their content', async () => {
    get.mockImplementation((url: string) => Promise.resolve(url.includes('calendar') ? { visits: [{ id: 'v1', at: today.toISOString(), status: 'confirmed' }] } : { data: [visit], meta: {} }))
    await i18n.changeLanguage('ar')
    const { container } = renderWithProviders(<VisitsCalendar />)

    expect(await screen.findByTestId('visits-calendar')).toHaveClass('min-w-0', 'max-w-full')
    screen.getByTestId('cal-view-month').click()

    const month = await screen.findByTestId('cal-month')
    const grid = month.firstElementChild as HTMLElement
    expect(grid).toHaveClass('grid-cols-7', 'min-w-0', 'w-full')
    const cell = await screen.findByTestId(`cal-cell-${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`)
    expect(cell).toHaveClass('min-w-0', 'overflow-hidden')
    // Nothing in the calendar fixes a pixel width that could not fit a 320px screen.
    expect(container.innerHTML).not.toMatch(/(?:min-w|w)-\[(?:3[2-9]\d|[4-9]\d\d)px\]/)
  })

  it('clips a long customer name and keeps the whole of it in the title', async () => {
    get.mockImplementation(() => Promise.resolve({ data: [visit], meta: {}, visits: [] }))
    await i18n.changeLanguage('ar')
    renderWithProviders(<VisitsCalendar />)

    const name = await screen.findByTestId('visit-lead')
    expect(name).toHaveClass('truncate', 'max-w-full')
    expect(name).toHaveAttribute('title', LONG)
  })

  it('shows each person\'s load as the server counted it, not as many as the page of 100 holds', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view'] } as unknown as User })
    get.mockImplementation((url: string) => {
      if (url.includes('users/assignable')) return Promise.resolve({ users: [{ id: 'r1', name: 'مندوب', role: 'sales' }] })
      if (url.includes('appointments/load')) return Promise.resolve({ people: [{ id: 'r1', name: 'مندوب', visits: 137 }], unassigned: 0, total: 137 })

      return Promise.resolve({ data: [visit], meta: {}, visits: [] })
    })
    await i18n.changeLanguage('ar')
    renderWithProviders(<VisitsCalendar />)

    await waitFor(() => expect(screen.getByTestId('cal-people-r1').textContent).toContain('137'))
    useAuth.setState({ user: null })
  })
})
