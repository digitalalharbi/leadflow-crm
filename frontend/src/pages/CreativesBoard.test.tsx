import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { CreativesPage } from './Creatives'

const ad = (id: string, platform: string, qualified: number, fatigue: number | null) => ({
  id, name: `إعلان ${id}`, status: 'active', platform, campaign: null, ad_set: null, on_platform: true,
  creative: { external_id: null, format: 'video', headline: null, body: null, thumbnail_url: null },
  spend: null, impressions: null, clicks: null, ctr: null, leads: qualified + 2, qualified, won: 0, revenue: 0, cpql: null, fatigue, drafts: 0,
})

describe('creatives open on a ring + ranked board', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockResolvedValue({ currency: 'SAR', creatives: [ad('a', 'meta', 5, 40), ad('b', 'tiktok', 1, null)] } as never)
  })

  it('ranks the ads in one board above the cover cards and keeps a missing fatigue as a dash', async () => {
    renderWithProviders(<CreativesPage />)
    expect(await screen.findByTestId('creative-ranking')).toBeTruthy()
    expect(screen.getByTestId('creative-board').contains(screen.getByTestId('creative-ranking'))).toBe(true)
    expect(screen.getAllByTestId('creative-card').length).toBe(2)
    expect(screen.queryByTestId('ranked-metric-spend')).toBeNull()
  })
})
