import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
vi.mock('@/components/campaigns/AgentsPanel', () => ({ AgentsPanel: () => null }))
vi.mock('@/components/campaigns/ProposalInbox', () => ({ ProposalInbox: () => null }))
vi.mock('@/components/campaigns/CampaignCard', () => ({ CampaignCard: () => null }))

import { CampaignsPage } from './Campaigns'

const row = (id: string, platform: string, leads: number, qualified: number, spend: number | null) => ({
  id, name: `حملة ${id}`, platform, status: 'active', origin: 'sync', objective: null, project: null, account: null, daily_budget: null,
  currency: 'SAR', last_synced_at: null, quality_score: null, quality_previous: null, spend_source: null, impressions: null, clicks: null, ctr: null,
  daily: [], leads, valid: leads, engaged: leads, qualified, interested: 0, visits: 0, reservations: 0, appointments: 1, won: 1, cold: 0, hot: 0,
  revenue: 0, spend, cpl: null, cpql: null, cost_per_appointment: null, cost_per_interested: null, cost_per_visit: null, cost_per_reservation: null,
  cac: null, cpa: null, roas: null, revenue_per_lead: null, qualified_rate: leads ? Math.round((qualified / leads) * 100) : null, won_rate: null, cold_rate: null,
})

describe('campaigns overview rides the shared boards', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['campaigns.view', 'revenue.view'] } as unknown as User })
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url === '/campaigns') {
        return Promise.resolve({
          currency: 'SAR', from: '2026-12-01', to: '2026-12-30',
          totals: { campaigns: 2, spend: null, leads: 30, valid: 30, engaged: 20, qualified: 10, interested: 0, visits: 0, reservations: 0, appointments: 2, won: 2, revenue: 0, cpl: null, cpql: null, cost_per_interested: null, cost_per_visit: null, cost_per_reservation: null, cac: null, cpa: null, roas: null, qualified_rate: 33, won_rate: null, mixed_currencies: false },
          campaigns: [row('a', 'meta', 20, 8, null), row('b', 'tiktok', 10, 2, null)],
        }) as never
      }
      return Promise.resolve({ platforms: [], items: [], data: [] }) as never
    })
  })

  it('shows the funnel with its overall rate and one ranked ring, and a dash where there is no spend', async () => {
    renderWithProviders(<CampaignsPage />)
    expect(await screen.findByTestId('campaign-funnel')).toBeTruthy()
    expect(screen.getByTestId('funnel-overall')).toBeTruthy()
    expect(screen.getByTestId('campaign-ranking')).toBeTruthy()
    expect(screen.getByTestId('ck-spend').textContent).toBe('—')
    expect(screen.queryByTestId('spend-trend')).toBeNull()
  })

  it('narrows the ranked list when a platform mark is pressed', async () => {
    renderWithProviders(<CampaignsPage />)
    const funnel = await screen.findByTestId('campaign-funnel')
    const marks = funnel.querySelectorAll('[data-testid="funnel-sources"] button')
    expect(marks.length).toBe(2)
    const before = screen.getByTestId('campaign-ranking').querySelectorAll('[data-testid="ranked-list"] > *').length
    fireEvent.click(marks[0])
    const after = screen.getByTestId('campaign-ranking').querySelectorAll('[data-testid="ranked-list"] > *').length
    expect(after).toBeLessThan(before)
  })

  it('shows the campaigns named by the leads, with no spend, when nothing is synced', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url === '/campaigns') {
        return Promise.resolve({
          currency: 'SAR', from: '2026-12-01', to: '2026-12-30', campaigns: [], totals: { campaigns: 0, leads: 0 },
          derived: [{ name: 'حملة الصيف', platform: 'snapchat', leads: 12, qualified: 3, interested: 0, visit: 0, reservation: 0, won: 0 }],
        }) as never
      }
      return Promise.resolve({ platforms: [], items: [], data: [] }) as never
    })
    renderWithProviders(<CampaignsPage />)
    expect(await screen.findByTestId('derived-campaigns')).toBeTruthy()
    expect(screen.getByTestId('derived-note')).toBeTruthy()
    expect(screen.getAllByTestId('derived-campaign').length).toBe(1)
  })
})
