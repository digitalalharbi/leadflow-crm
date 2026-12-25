import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { AttributionPanel } from './AttributionPanel'

const row = (key: string, over: Record<string, unknown> = {}) => ({ key, label: null, clicks: 0, leads: 0, qualified: 0, interested: 0, appointments: 0, visits: 0, reservations: 0, won: 0, revenue: 0, conversion: null, ...over })

describe('AttributionPanel on an older workspace', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('shows a dash where nothing was ever credited, keeps every campaign choice visible as a chip, and narrows by one', async () => {
    const campaigns = Array.from({ length: 12 }, (_, n) => ({ id: `c${n}`, name: `حملة قديمة رقم ${n}` }))
    const asked: Array<Record<string, unknown> | undefined> = []
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string, params?: Record<string, unknown>) => {
      if (url === '/tracking/attribution/options') return { campaigns, ads: [], creatives: [], partners: [], reps: [], platforms: [] } as never
      if (url === '/tracking/attribution/compare') return { dimension: 'link', models: [], rows: [] } as never
      if (url === '/tracking/attribution') {
        asked.push(params)

        // Rows with no label, no revenue and no conversion: nothing to name.
        return { model: 'last_touch', dimension: 'link', from: '2026-01-01', to: '2026-01-31', days: 30, totals: { leads: 0, unattributed: 0, unattributed_percent: null, qualified: 0, interested: 0, appointments: 0, visits: 0, reservations: 0, won: 0, revenue: 0 }, rows: [row('old-link')] } as never
      }

      return { projects: [] } as never
    })

    renderWithProviders(<AttributionPanel days={30} />)

    expect(await screen.findByTestId('answer-revenue-none')).toHaveTextContent('—')
    expect(await screen.findByTestId('attr-filter-campaign-c11')).toBeInTheDocument()
    expect(screen.queryByTestId('attr-filter-campaign-option-c11')).toBeNull()

    fireEvent.click(screen.getByTestId('attr-filter-campaign-c3'))
    await waitFor(() => expect(asked.some((p) => p?.campaign_id === 'c3')).toBe(true))
  })
})
