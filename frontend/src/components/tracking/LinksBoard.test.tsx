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
  weakest: { link: { id: 'a', token: 'toka', name: 'رابط a', channel: 'meta', clicks: 30, leads: 0, rate: 0, average: 12.5, reason: 'no_leads' }, campaign: null },
}
const fetchCentre = vi.fn((_d: number, _c?: string) => Promise.resolve(centre))
const withWeakest = (weakest: LinkCentreData['weakest']) => fetchCentre.mockImplementation(() => Promise.resolve({ ...centre, weakest }))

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

describe('the figures open their lists, and the weakest link comes with its actions', () => {
  it('the unknown number, the funnel steps and the trend rows link to the lists the server counts', async () => {
    renderWithProviders(<LinksBoard links={[link('a', 'meta', 30, 0), link('b', 'tiktok', 10, 3)]} days={30} canMoney canEdit actionsFor={actions} />)

    await screen.findByTestId('unknown-leads')
    expect(screen.getByTestId('unknown-open')).toHaveAttribute('href', '/leads?touched=0&date_from=2026-12-01&date_to=2026-12-30')
    expect(screen.getByTestId('trend-qualified-open')).toHaveAttribute('href', '/leads?date_from=2026-12-01&date_to=2026-12-30&touched=1&funnel=qualified')
    expect(screen.getByTestId('trend-leads-open')).toHaveAttribute('href', '/leads?date_from=2026-12-01&date_to=2026-12-30&touched=1')
    // Taps are not leads: no list is promised for them.
    expect(screen.queryByTestId('trend-clicks-open')).not.toBeInTheDocument()
  })

  it('names the link with taps and no leads, and pausing it is asked twice', async () => {
    const a = actions()
    renderWithProviders(<LinksBoard links={[link('a', 'meta', 30, 0), link('b', 'tiktok', 10, 3)]} days={30} canMoney canEdit actionsFor={() => a} />)

    const panel = await screen.findByTestId('weakest-link')
    expect(panel).toHaveTextContent('رابط a')
    expect(screen.getByTestId('weakest-leads')).toHaveAttribute('href', '/leads?date_from=2026-12-01&date_to=2026-12-30&tracking_link=a')
    await userEvent.click(screen.getByTestId('weakest-pause'))
    expect(a.onToggle).not.toHaveBeenCalled()
    await userEvent.click(screen.getByTestId('weakest-pause-confirm'))
    expect(a.onToggle).toHaveBeenCalledTimes(1)
    await userEvent.click(screen.getByTestId('weakest-fix'))
    expect(a.onEdit).toHaveBeenCalled()
  })

  it('a link the server names beyond the loaded page still opens its list and its analytics, but cannot be edited from a row we do not hold', async () => {
    const onOpenAnalytics = vi.fn()
    renderWithProviders(<LinksBoard links={[link('z', 'meta', 30, 9)]} days={30} canMoney canEdit actionsFor={actions} onOpenAnalytics={onOpenAnalytics} />)
    await screen.findByTestId('weakest-link')
    expect(screen.getByTestId('weakest-leads')).toHaveAttribute('href', expect.stringContaining('tracking_link=a'))
    await userEvent.click(screen.getByTestId('weakest-analytics'))
    expect(onOpenAnalytics).toHaveBeenCalledWith('a')
    expect(screen.queryByTestId('weakest-pause')).not.toBeInTheDocument()
    expect(screen.queryByTestId('weakest-fix')).not.toBeInTheDocument()
  })

  it('the attention chip shows the server count over every link, not the few loaded', async () => {
    fetchCentre.mockImplementation(() => Promise.resolve({ ...centre, states: { paused: 0, expired: 1, quiet: 300, leaky: 5, earning: 2, running: 0, attention: 306 } }))
    renderWithProviders(<LinksBoard links={[link('b', 'tiktok', 30, 12)]} days={30} canMoney canEdit actionsFor={actions} />)
    await waitFor(() => expect(screen.getByText(/· 306/)).toBeInTheDocument())
    fetchCentre.mockImplementation(() => Promise.resolve(centre))
  })

  it('without edit rights the panel offers no pause and no fix; with nothing weak it is not drawn at all', async () => {
    const { unmount } = renderWithProviders(<LinksBoard links={[link('a', 'meta', 30, 0)]} days={30} canMoney canEdit={false} actionsFor={actions} />)
    await screen.findByTestId('weakest-link')
    expect(screen.queryByTestId('weakest-pause')).not.toBeInTheDocument()
    expect(screen.queryByTestId('weakest-fix')).not.toBeInTheDocument()
    unmount()

    withWeakest({ link: null, campaign: null })
    renderWithProviders(<LinksBoard links={[link('b', 'tiktok', 30, 12), link('c', 'meta', 5, 0)]} days={30} canMoney canEdit actionsFor={actions} />)
    await screen.findByTestId('unknown-leads')
    expect(screen.queryByTestId('weakest-panel')).not.toBeInTheDocument()
  })
})
