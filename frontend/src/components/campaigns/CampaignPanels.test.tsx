import { describe, expect, it, vi } from 'vitest'
import { render, screen, within, fireEvent } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { OperationsPanel } from './OperationsPanel'
import { RevenuePanel } from './RevenuePanel'
import { useAuth } from '@/stores/auth'

const { longName, ops, rev } = vi.hoisted(() => {
  const longName = 'حملة طويلة الاسم جدًا تتجاوز عرض البطاقة بكثير ولا تنتهي أبدًا في هذا المكان'
  const base = (id: string, name: string, over: Record<string, unknown> = {}) => ({
    id, name, platform: 'meta', status: 'active', origin: 'sync', objective: null, project: null, account: null, daily_budget: 100, currency: 'SAR',
    last_synced_at: null, quality_score: null, quality_previous: null, spend_source: 'platform', impressions: null, clicks: null, ctr: null, daily: [],
    leads: 10, valid: 9, engaged: 5, qualified: 4, interested: 3, visits: 2, reservations: 1, won: 1, spend: 500, revenue: 2000, cpl: 50, cac: 500, roas: 4,
    pending_proposals: 0, can: [], instant: [], ...over,
  })
  const good = { score: 90, class: 'excellent', confidence: 'high', components: [], why: [], action: null }
  const none = { score: null, class: null, confidence: 'none', components: [], why: [], action: null }
  const ops = {
    sandbox: false, currency: 'SAR', from: '', to: '', self_approval: { enabled: false, actions: [], max_budget_change_pct: 0 },
    totals: { spend: 1000, leads: 20 }, classes: { excellent: 1 },
    campaigns: [base('a', longName, { quality: good, pending_proposals: 2 }), base('b', 'حملة ثانية', { quality: none })],
  }
  const rev = {
    currency: 'SAR', totals: { spend: 1000, leads: 20, interested: 6, visits: 4, reservations: 2, won: 2, revenue: 4000, roas: 4, cac: 500, cpl: 50, cost_per_interested: null, cost_per_visit: null, cost_per_reservation: null },
    comparison: {}, funnel: [], trend: [], mix: { platforms: [], revenue_by_campaign: [] }, rankings: { roas: [], cpl: [], reservations: [], wasted: [] }, heatmap: { steps: [], rows: [] },
    campaigns: [base('a', longName), base('b', 'حملة بلا عائد', { roas: null, revenue: 0 }), base('c', 'حملة خاسرة', { roas: 0.5 })],
  }

  return { longName, ops, rev }
})

vi.mock('@/features/campaignOps', async (orig) => ({ ...(await orig<typeof import('@/features/campaignOps')>()), useOperations: () => ({ isLoading: false, data: ops }) }))
vi.mock('@/features/campaigns', async (orig) => ({ ...(await orig<typeof import('@/features/campaigns')>()), useCampaignRevenue: () => ({ isLoading: false, isError: false, data: rev }) }))

function mount(ui: React.ReactElement) {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['*'] } as never })

  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>)
}

describe('Campaign Operations cards', () => {
  it('draws one card per campaign, equal to the rows, with the full name on hover', () => {
    mount(<OperationsPanel days={30} platform="" />)
    expect(screen.getByTestId('ops-table').querySelectorAll('[data-testid^="ops-row-"]')).toHaveLength(2)
    expect(screen.getAllByTitle(longName).length).toBeGreaterThan(0)
  })

  it('shows a dash, not a verdict, for a campaign with too little data, and the pending badge only where there is one', () => {
    mount(<OperationsPanel days={30} platform="" />)
    expect(within(screen.getByTestId('ops-row-b')).getByTestId('quality-none')).toBeTruthy()
    expect(screen.getByTestId('ops-pending-a')).toBeTruthy()
    expect(screen.queryByTestId('ops-pending-b')).toBeNull()
  })

  it('opens the reasons from the card and filters by status with chips, not a list', () => {
    mount(<OperationsPanel days={30} platform="" />)
    fireEvent.click(screen.getByTestId('ops-toggle-a'))
    expect(screen.getByTestId('ops-detail-a')).toBeTruthy()
    expect(document.querySelector('select')).toBeNull()
    expect(screen.getByTestId('ops-status-filter-active')).toBeTruthy()
  })
})

describe('Campaign Revenue cards', () => {
  it('one card per campaign, a dash where return is not computable, bad tone under 1x', () => {
    mount(<RevenuePanel days={30} platform="" />)
    expect(screen.getByTestId('revenue-cards').children).toHaveLength(3)
    expect(screen.getByTestId('revenue-row-b').textContent).toContain('—')
    expect(screen.getByTestId('revenue-row-b').getAttribute('data-tone')).toBe('neutral')
    expect(screen.getByTestId('revenue-row-c').getAttribute('data-tone')).toBe('bad')
    expect(screen.getByTestId('revenue-row-a').getAttribute('data-tone')).toBe('good')
    expect(screen.getAllByTitle(longName).length).toBeGreaterThan(0)
  })
})
