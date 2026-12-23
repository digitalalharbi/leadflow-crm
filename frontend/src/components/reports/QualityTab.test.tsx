import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const row = (key: string, over: Record<string, unknown> = {}) => ({
  key, label: key, platform: 'meta', spend: 1000, leads: 40, valid: 30, contactable: 25, engaged: 20, qualified: 10, appointments: 4, won: 2, revenue: 5000,
  cpl: 25, cpql: 100, cac: 500, roas: 5, qualified_rate: 25, valid_rate: 75, contactable_rate: 62, engaged_rate: 50, appointment_rate: 10, won_rate: 5, revenue_per_lead: 125, index: 60, ...over,
})

vi.mock('@/lib/api', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/lib/api')>()),
  apiGet: () => Promise.resolve({ currency: 'SAR', rows: [row('meta'), row('tiktok', { platform: 'tiktok', qualified: 0, qualified_rate: null })] }),
}))

import { QualityTab } from './QualityTab'

describe('QualityTab', () => {
  beforeEach(async () => { HTMLElement.prototype.scrollTo = vi.fn(); await i18n.changeLanguage('ar') })

  it('shows the funnel with its leak, the platforms on the ring board and the period against the one before — no plain table', async () => {
    renderWithProviders(<QualityTab dateFrom="2026-12-01" dateTo="2026-12-10" />)
    await waitFor(() => expect(screen.getByTestId('quality-board')).toBeInTheDocument())
    expect(screen.getByTestId('quality-funnel')).toBeInTheDocument()
    expect(screen.queryByTestId('quality-table')).toBeNull()
    await waitFor(() => expect(screen.getByTestId('quality-trends-board')).toBeInTheDocument())
    // Every figure of the old table is a chip of the board; a cost never feeds the ring.
    expect(screen.getByTestId('ranked-metric-cac')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('ranked-metric-cpl'))
    expect(screen.getByTestId('ranked-total').textContent).toBe('—')
    expect(screen.getByTestId('quality-ranking')).toBeInTheDocument()
    expect(screen.getByTestId('ranked-row-tiktok')).toBeInTheDocument()
  })
})
