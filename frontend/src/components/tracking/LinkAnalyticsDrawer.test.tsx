import { beforeAll, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { LinkAnalyticsDrawer } from './LinkAnalyticsDrawer'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const funnel = ['click', 'view', 'form_start', 'submit', 'qualified', 'interested', 'visit', 'reservation', 'won'].map((key) => ({ key, count: 0, drop_off: null, of_start: null }))
const base = (counts: Record<string, number | null>, rates: Record<string, number | null>) => ({
  link: { id: 'l1', name: 'إعلان' }, range: { from: '', to: '', days: 30 }, health: { status: 'healthy', checks: [] }, recent: [],
  analytics: { counts: { clicks: 0, unique_visitors: 0, leads: 0, qualified: 0, won: 0, whatsapp: 0, revenue: null, ...counts }, rates, funnel, trend: [] },
})

describe('what the server said about each submission', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('shows the four verdicts and the share kept', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(base({ accepted_new: 2, accepted_returning: 1, duplicate_replays: 1, rejected: 1 }, { acceptance_rate: 60 }) as never)
    renderWithProviders(<LinkAnalyticsDrawer linkId="l1" onClose={vi.fn()} />)

    expect(await screen.findByTestId('verdict-accepted_new')).toHaveTextContent('2')
    expect(screen.getByTestId('verdict-rejected')).toHaveTextContent('1')
    expect(screen.getByTestId('verdict-rate')).toHaveTextContent('60%')
  })

  it('a link from before the trail existed reads "—" everywhere, never 0 and never a rate', async () => {
    // An older server may omit the keys altogether; a newer one sends zeros with a null rate.
    vi.spyOn(api, 'apiGet').mockResolvedValue(base({}, {}) as never)
    renderWithProviders(<LinkAnalyticsDrawer linkId="l1" onClose={vi.fn()} />)

    const strip = await screen.findByTestId('analytics-verdicts')
    for (const k of ['accepted_new', 'accepted_returning', 'duplicate_replays', 'rejected']) expect(screen.getByTestId(`verdict-${k}`)).toHaveTextContent('—')
    expect(screen.getByTestId('verdict-rate')).toHaveTextContent('—')
    expect(strip.textContent).not.toMatch(/NaN|undefined|null/)
  })

  it('a tap is a tap: taps and the messages that really arrived are shown apart, and no connection reads "—"', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(base({ whatsapp: 4, whatsapp_messages: 2, whatsapp_conversations: 2 }, {}) as never)
    const { unmount } = renderWithProviders(<LinkAnalyticsDrawer linkId="l1" onClose={vi.fn()} />)
    expect(await screen.findByTestId('wa-taps')).toHaveTextContent('4')
    expect(screen.getByTestId('wa-messages')).toHaveTextContent('2')
    unmount()

    vi.spyOn(api, 'apiGet').mockResolvedValue(base({ whatsapp: 4, whatsapp_messages: null, whatsapp_conversations: null }, {}) as never)
    renderWithProviders(<LinkAnalyticsDrawer linkId="l1" onClose={vi.fn()} />)
    expect(await screen.findByTestId('wa-messages')).toHaveTextContent('—')
    expect(screen.getByTestId('wa-conversations')).toHaveTextContent('—')
  })

  it('the leads, qualified and won figures open the list of that link for that period; a tap opens none', async () => {
    const payload = base({ clicks: 40, leads: 6, qualified: 3, won: 1 }, {}) as unknown as { range: { from: string; to: string }; analytics: { funnel: { key: string; count: number; drop_off: null; of_start: null }[] } }
    payload.range = { from: '2026-12-01', to: '2026-12-30' }
    payload.analytics.funnel = ['click', 'qualified', 'won'].map((key) => ({ key, count: 1, drop_off: null, of_start: null }))
    vi.spyOn(api, 'apiGet').mockResolvedValue(payload as never)
    renderWithProviders(<LinkAnalyticsDrawer linkId="l1" onClose={vi.fn()} />)

    expect(await screen.findByTestId('trend-leads-open')).toHaveAttribute('href', '/leads?date_from=2026-12-01&date_to=2026-12-30&tracking_link=l1')
    expect(screen.getByTestId('trend-qualified-open')).toHaveAttribute('href', '/leads?date_from=2026-12-01&date_to=2026-12-30&tracking_link=l1&funnel=qualified')
    expect(screen.getByTestId('trend-won-open')).toHaveAttribute('href', expect.stringContaining('funnel=won'))
    expect(screen.queryByTestId('trend-clicks-open')).not.toBeInTheDocument()
  })
})
