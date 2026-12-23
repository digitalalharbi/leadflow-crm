import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const totals = { spend: null, leads: 40, valid: 30, engaged: 20, qualified: 10, appointments: 4, won: 2, cpl: null, cpql: null, roas: null, qualified_rate: 25 }

vi.mock('@/lib/api', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/lib/api')>()),
  apiGet: () => Promise.resolve({
    group: 'platform', currency: 'SAR', totals,
    rows: [{ key: 'meta', name: null, ...totals }, { key: 'tiktok', name: null, ...totals, qualified: 0, qualified_rate: null }],
    attribution: { synced_campaigns: 2, campaign_basis_available: true },
    source_attribution: { basis: 'lead_source', rows: [{ source: 'meta', leads: 30, qualified: 8, interested: 5, visit: 2, reservation: 1, won: 1, revenue: 1000 }], totals: {} },
  }),
}))

import { MarketingSalesTab } from './MarketingSalesTab'

describe('MarketingSalesTab', () => {
  beforeEach(async () => { HTMLElement.prototype.scrollTo = vi.fn(); await i18n.changeLanguage('ar') })

  it('reads on the shared boards; spend nobody entered is a dash, never a zero', async () => {
    renderWithProviders(<MarketingSalesTab dateFrom="2026-12-01" dateTo="2026-12-10" />)
    await waitFor(() => expect(screen.getByTestId('source-board')).toBeInTheDocument())
    expect(screen.getByTestId('marketing-funnel')).toBeInTheDocument()
    expect(screen.getByTestId('marketing-board')).toBeInTheDocument()
    await waitFor(() => expect(screen.getByTestId('marketing-trends-board')).toBeInTheDocument())
    expect(screen.getByTestId('trend-spend-now').textContent).toBe('—')
    expect(screen.queryByTestId('marketing-group-card')).toBeNull()
  })
})
