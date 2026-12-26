import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { apiGet } from '@/lib/api'

vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), apiGet: vi.fn() }))

import { QualityTab } from './QualityTab'
import { MarketingSalesTab } from './MarketingSalesTab'

const report = { name: '', template: 'management', days: 30, from: '2026-12-01', to: '2026-12-10', generated_at: '', currency: 'SAR', compare: true, refresh_seconds: 60, previous: { from: '2026-11-21', to: '2026-11-30' } }
const base = { report, sections: [], workspace: { name: null, color: null, logo_url: null } }

const figures = (over: Record<string, unknown> = {}) => ({
  leads: 40, valid: 30, contactable: 25, engaged: 20, qualified: 10, appointments: 4, won: 2, spend: 1000, revenue: 5000, cpl: 25, cpql: 100, cac: 500, roas: 5,
  qualified_rate: 25, won_rate: 5, cost_per_stage: { leads: 25, valid: 33, engaged: 50, qualified: 100, appointments: 250, won: 500 }, ...over,
})

describe('QualityTab', () => {
  beforeEach(async () => { HTMLElement.prototype.scrollTo = vi.fn(); await i18n.changeLanguage('ar'); vi.mocked(apiGet).mockReset() })

  it('draws the funnel, the ring board and the comparison from the report payload and sends the screen filters to the server', async () => {
    vi.mocked(apiGet).mockResolvedValue({
      ...base,
      quality: {
        level: 'source',
        rows: [{ key: 'meta', ...figures(), index: 60 }, { key: 'tiktok', ...figures({ qualified: 0, qualified_rate: null, spend: null, cpl: null, cpql: null, cac: null, roas: null }), index: 20 }],
        totals: figures(),
        previous_totals: figures({ leads: 20, qualified: 4, spend: null, cpl: null }),
      },
    })
    renderWithProviders(<QualityTab filters={{ date_from: '2026-12-01', date_to: '2026-12-10', 'platform[]': 'meta' }} />)

    await waitFor(() => expect(screen.getByTestId('quality-board')).toBeInTheDocument())
    expect(screen.getByTestId('quality-funnel')).toBeInTheDocument()
    expect(screen.getByTestId('quality-trends-board')).toBeInTheDocument()
    expect(screen.queryByTestId('quality-table')).toBeNull()
    // A cost nobody has is a dash on its own row, and a cost chip never feeds the ring.
    fireEvent.click(screen.getByTestId('ranked-metric-cpl'))
    expect(screen.getByTestId('ranked-total').textContent).toBe('—')
    // The earlier period's missing spend is a dash, not a fall to zero.
    expect(screen.getByTestId('trend-spend-before').textContent).toBe('—')

    const boardCall = vi.mocked(apiGet).mock.calls.find((c) => (c[1] as Record<string, unknown> | undefined)?.sections !== undefined)
    const params = boardCall![1] as Record<string, unknown>
    expect(params.sections).toEqual(['quality'])
    expect(params['platform[]']).toBe('meta')
    expect(params.level).toBe('source')
    expect(params.compare).toBe(1)
  })

  it('offers no money chip or stage cost when the server held the money back', async () => {
    const hidden = { leads: 40, valid: 30, engaged: 20, qualified: 10, appointments: 4, won: 2, qualified_rate: 25 }
    vi.mocked(apiGet).mockResolvedValue({ ...base, quality: { level: 'source', rows: [{ key: 'meta', ...hidden }], totals: hidden, previous_totals: null } })
    renderWithProviders(<QualityTab filters={{}} />)

    await waitFor(() => expect(screen.getByTestId('quality-board')).toBeInTheDocument())
    for (const key of ['spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue']) expect(screen.queryByTestId(`ranked-metric-${key}`)).toBeNull()
    expect(screen.queryByTestId('quality-trends-board')).toBeNull()
  })

  it('changes level on the server, and an empty period is one empty state', async () => {
    vi.mocked(apiGet).mockResolvedValue({ ...base, quality: { level: 'source', rows: [], totals: {}, previous_totals: null } })
    renderWithProviders(<QualityTab filters={{}} />)
    await waitFor(() => expect(apiGet).toHaveBeenCalled())
    expect(screen.queryByTestId('quality-board')).toBeNull()

    fireEvent.click(screen.getByTestId('tab-campaign'))
    await waitFor(() => expect((vi.mocked(apiGet).mock.calls[vi.mocked(apiGet).mock.calls.length - 1][1] as Record<string, unknown>).level).toBe('campaign'))
  })
})

describe('MarketingSalesTab', () => {
  beforeEach(async () => { HTMLElement.prototype.scrollTo = vi.fn(); await i18n.changeLanguage('ar'); vi.mocked(apiGet).mockReset() })

  const sources = { rows: [{ source: 'meta', leads: 30, qualified: 8, interested: 5, visit: 2, reservation: 1, won: 1 }], totals: { leads: 30 }, previous_totals: null }

  it('reads on the shared boards; spend nobody entered is a dash, never a zero', async () => {
    const totals = figures({ spend: null, cpl: null, cpql: null, cac: null, roas: null, cost_per_stage: { leads: null } })
    vi.mocked(apiGet).mockResolvedValue({
      ...base,
      marketing_sales: {
        group: 'platform', basis: { synced_campaigns: 2, campaign_basis_available: true, by_person: false },
        rows: [{ key: 'meta', name: null, ...totals }, { key: 'tiktok', name: null, ...totals, qualified: 0, qualified_rate: null }],
        totals, previous_totals: figures({ spend: null, cpl: null }), sources,
      },
    })
    renderWithProviders(<MarketingSalesTab filters={{ date_from: '2026-12-01', date_to: '2026-12-10' }} />)

    await waitFor(() => expect(screen.getByTestId('source-board')).toBeInTheDocument())
    expect(screen.getByTestId('marketing-funnel')).toBeInTheDocument()
    expect(screen.getByTestId('marketing-board')).toBeInTheDocument()
    expect(screen.getByTestId('trend-spend-now').textContent).toBe('—')
    // Revenue was withheld from the sources, so it is not a chip there.
    expect(screen.queryByTestId('source-board')?.querySelector('[data-testid="ranked-metric-revenue"]')).toBeNull()
    const boardCall = vi.mocked(apiGet).mock.calls.find((c) => (c[1] as Record<string, unknown> | undefined)?.sections !== undefined)
    const params = boardCall![1] as Record<string, unknown>
    expect(params.sections).toEqual(['marketing_sales'])
    expect(params.group).toBe('platform')
  })

  it('shows only the source board without synced campaigns, and none of the campaign boards', async () => {
    vi.mocked(apiGet).mockResolvedValue({
      ...base,
      marketing_sales: { group: 'platform', basis: { synced_campaigns: 0, campaign_basis_available: false, by_person: false }, rows: [], totals: null, previous_totals: null, sources },
    })
    renderWithProviders(<MarketingSalesTab filters={{}} />)

    await waitFor(() => expect(screen.getByTestId('source-board')).toBeInTheDocument())
    expect(screen.getByTestId('no-synced-campaigns')).toBeInTheDocument()
    expect(screen.queryByTestId('marketing-funnel')).toBeNull()
  })

  it('with one person chosen there is no campaign basis and no empty-campaign message', async () => {
    vi.mocked(apiGet).mockResolvedValue({
      ...base,
      marketing_sales: { group: 'platform', basis: { synced_campaigns: 0, campaign_basis_available: false, by_person: true }, rows: [], totals: null, previous_totals: null, sources },
    })
    renderWithProviders(<MarketingSalesTab filters={{ assigned_to: 'u1' }} />)

    await waitFor(() => expect(screen.getByTestId('source-board')).toBeInTheDocument())
    expect(screen.queryByTestId('no-synced-campaigns')).toBeNull()
  })
})
