import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, within } from '@testing-library/react'
import { render } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { CreativesPage } from './Creatives'
import { CampaignsPage } from './Campaigns'

/**
 * Campaigns and creatives of workspaces that existed before the redesign: a campaign synced with no spend and no
 * project, an ad with no campaign, no headline, no thumbnail, a name that never ends and money in the hundreds of
 * millions. An absent value is "—" (never a 0 nobody measured), a long name is clipped with its full text on hover,
 * and a workspace with no campaigns says so.
 */
const { long, mode } = vi.hoisted(() => ({
  long: 'حملة قديمة باسم طويل جدًا يتجاوز عرض البطاقة بكثير ولا ينتهي عند أي حد معقول للقراءة أبدًا',
  mode: { value: 'sparse' as 'sparse' | 'empty' },
}))

vi.mock('@/components/campaigns/AgentsPanel', () => ({ AgentsPanel: () => null }))
vi.mock('@/components/campaigns/ProposalInbox', () => ({ ProposalInbox: () => null }))
vi.mock('@/components/campaigns/CampaignCard', () => ({ CampaignCard: ({ campaign }: { campaign: { name: string } }) => <div data-testid="legacy-campaign" title={campaign.name}>{campaign.name}</div> }))
vi.mock('@/features/creatives', async (orig) => ({
  ...(await orig<typeof import('@/features/creatives')>()),
  useCreatives: () => ({
    isLoading: false,
    data: {
      currency: 'SAR',
      creatives: mode.value === 'empty' ? [] : [{
        id: 'x', name: long, status: 'active', platform: null, campaign: null, ad_set: null, on_platform: true,
        creative: null, spend: null, impressions: null, clicks: null, ctr: null, leads: 0, qualified: 0, won: 0, revenue: 987654321, cpql: null, fatigue: null, drafts: 0,
      }],
    },
  }),
  useDrafts: () => ({ data: { drafts: [] }, isLoading: false }),
}))

const campaign = {
  id: 'old', name: long, platform: 'meta', status: 'active', origin: 'sync', objective: null, project: null, account: null, daily_budget: null,
  currency: 'SAR', last_synced_at: null, quality_score: null, quality_previous: null, spend_source: null, impressions: null, clicks: null, ctr: null,
  daily: [], leads: 0, valid: 0, engaged: 0, qualified: 0, interested: 0, visits: 0, reservations: 0, appointments: 0, won: 0, cold: 0, hot: 0,
  revenue: 0, spend: null, cpl: null, cpql: null, cost_per_appointment: null, cost_per_interested: null, cost_per_visit: null, cost_per_reservation: null,
  cac: null, cpa: null, roas: null, revenue_per_lead: null, qualified_rate: null, won_rate: null, cold_rate: null,
}

describe('legacy campaigns and creatives', () => {
  beforeEach(async () => {
    mode.value = 'sparse'
    await i18n.changeLanguage('ar')
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['campaigns.view', 'revenue.view'] } as unknown as User })
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url === '/campaigns') {
        const list = mode.value === 'empty' ? [] : [campaign]
        return Promise.resolve({
          currency: 'SAR', from: '2026-12-01', to: '2026-12-30',
          totals: { campaigns: list.length, spend: null, leads: 0, valid: 0, engaged: 0, qualified: 0, interested: 0, visits: 0, reservations: 0, appointments: 0, won: 0, revenue: 0, cpl: null, cpql: null, cost_per_interested: null, cost_per_visit: null, cost_per_reservation: null, cac: null, cpa: null, roas: null, qualified_rate: null, won_rate: null, mixed_currencies: false },
          campaigns: list,
        }) as never
      }
      return Promise.resolve({ platforms: [], items: [], data: [] }) as never
    })
  })

  it('creatives: an ad with no campaign, spend or signal shows dashes, no invented zero verdict, big revenue compact, full name on hover', () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['campaigns.view'] } as unknown as User })
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><CreativesPage /></MemoryRouter></QueryClientProvider>)
    const card = within(screen.getByTestId('creative-grid')).getByTestId('creative-card')
    expect(screen.getByTestId('creative-verdict').textContent).toContain('—')
    expect(within(card).queryByTestId('creative-fatigue')).toBeNull()
    expect(card.textContent).not.toContain('987654321')
    expect(within(card).getAllByText('—').length).toBeGreaterThan(0)
    expect(within(card).getAllByTitle(long).length).toBeGreaterThan(0)
  })

  it('creatives: with no ads the page does not draw a grid', () => {
    mode.value = 'empty'
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['campaigns.view'] } as unknown as User })
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><CreativesPage /></MemoryRouter></QueryClientProvider>)
    expect(screen.queryByTestId('creative-card')).toBeNull()
  })

  it('campaigns: a synced campaign with no spend keeps spend as a dash and no spend trend', async () => {
    renderWithProviders(<CampaignsPage />)
    expect((await screen.findByTestId('ck-spend')).textContent).toBe('—')
    expect(screen.queryByTestId('spend-trend')).toBeNull()
  })

  it('campaigns: a workspace with none shows an empty state, not a board of zeros', async () => {
    mode.value = 'empty'
    renderWithProviders(<CampaignsPage />)
    expect(await screen.findByText(i18n.t('campaigns.emptyTitle'))).toBeTruthy()
    expect(screen.queryByTestId('campaign-funnel')).toBeNull()
  })
})
