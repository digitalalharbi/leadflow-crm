import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { renderWithProviders } from '@/test/utils'
import { LinksBoard } from './LinksBoard'
import type { LinkCentreData, TrackingLink } from '@/features/tracking'

const centre: LinkCentreData = {
  range: { from: '2026-12-01', to: '2026-12-30', days: 30 },
  counts: { clicks: 100, previous: null, unique_visitors: 80, leads: 10, qualified: 4, won: 1, revenue: 500, whatsapp: 7 },
  previous: { clicks: 50, unique_visitors: 40, leads: 10, qualified: 2, won: 0, revenue: 0, whatsapp: 7 },
  funnel: [{ key: 'click', count: 100, drop_off: null, of_start: 100 }, { key: 'qualified', count: 4, drop_off: 96, of_start: 4 }, { key: 'won', count: 1, drop_off: 75, of_start: 1 }],
  trend: [],
  unknown: { leads: 6, claimed: 10, previous: 3 },
  sparks: { a: { clicks: [1, 2, 3], leads: [0, 1, 0] } },
}
const fetchCentre = vi.fn((_d: number, _c?: string) => Promise.resolve(centre))

vi.mock('@/features/tracking', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/tracking')>()),
  fetchCentre: (d: number, c?: string) => fetchCentre(d, c),
}))

const link = (id: string, channel: TrackingLink['channel'], clicks: number, leads: number, active = true): TrackingLink => ({
  id, token: `tok${id}`, url: `https://mohtam.test/t/tok${id}`, name: `رابط ${id}`, kind: 'link', channel, landing_page: null, branch: null, destination_url: null, utm: {},
  is_active: active, is_live: active, expires_at: null,
  stats: { clicks, visitors: clicks, visits: 0, forms: 0, whatsapp_clicks: 0, call_clicks: 0, leads, qualified: 0, won: 0, revenue: 0, conversion: null, last_event_at: null },
})
const actions = () => ({ onCopy: vi.fn(), onQr: vi.fn(), onAnalytics: vi.fn(), onEdit: vi.fn(), onTest: vi.fn(), onToggle: vi.fn() })

describe('the links board', () => {
  it('draws unknown apart from the funnel and states each link by what it did', async () => {
    renderWithProviders(<LinksBoard links={[link('a', 'meta', 30, 0), link('b', 'tiktok', 10, 3), link('c', 'google', 0, 0, false)]} days={30} canMoney canEdit actionsFor={actions} />)

    expect(await screen.findByTestId('unknown-leads')).toHaveTextContent('6')
    expect(screen.getByTestId('unknown-share')).toHaveTextContent('38%')
    expect(screen.getByTestId('link-state-toka')).toHaveAttribute('data-state', 'leaky')
    expect(screen.getByTestId('link-state-tokb')).toHaveAttribute('data-state', 'earning')
    expect(screen.getByTestId('link-state-tokc')).toHaveAttribute('data-state', 'paused')
    // Clicks doubled against the period before: the change is worked from the raw numbers.
    expect(screen.getByTestId('trend-clicks')).toHaveTextContent('+100%')
  })

  it('a channel chip narrows the figures on the server and the cards together', async () => {
    const user = userEvent.setup()
    renderWithProviders(<LinksBoard links={[link('a', 'meta', 30, 0), link('b', 'tiktok', 10, 3)]} days={30} canMoney canEdit actionsFor={actions} />)
    await screen.findByTestId('link-tokb')
    await user.click(screen.getByTestId('links-channel-tiktok'))

    await waitFor(() => expect(fetchCentre).toHaveBeenLastCalledWith(30, 'tiktok'))
    expect(screen.queryByTestId('link-toka')).toBeNull()
    expect(screen.getByTestId('link-tokb')).toBeInTheDocument()
  })

  it('pausing is asked twice and revenue is absent without the money permission', async () => {
    const a = actions()
    const user = userEvent.setup()
    renderWithProviders(<LinksBoard links={[link('b', 'tiktok', 10, 3)]} days={30} canMoney={false} canEdit actionsFor={() => a} />)
    await screen.findByTestId('link-tokb')
    expect(screen.queryByTestId('trend-revenue')).toBeNull()

    await user.click(screen.getByTestId('toggle-link-tokb'))
    expect(a.onToggle).not.toHaveBeenCalled()
    await user.click(screen.getByTestId('confirm-toggle-tokb'))
    expect(a.onToggle).toHaveBeenCalledTimes(1)
  })
})
