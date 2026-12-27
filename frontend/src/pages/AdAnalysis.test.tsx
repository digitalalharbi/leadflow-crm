import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AdAnalysisPage } from './AdAnalysis'
import { DiscoveryPanel } from '@/components/campaigns/ad/DiscoveryPanel'
import { useAuth } from '@/stores/auth'

const longName = 'إعلان طويل الاسم جدًا يتجاوز عرض الشاشة الصغيرة بكثير ولا ينتهي هنا أبدًا'
const cell = (value: number | null, reason: string | null = null) => ({ value, reason })

vi.mock('@/features/adHierarchy', () => ({
  useAdKpis: () => ({
    isLoading: false,
    data: [{ id: 'u', external_id: 'A1', name: longName, level: 'ad', kpis: {
      spend: cell(300), impressions: cell(50000), clicks: cell(600), ctr: cell(1.2), cpc: cell(0.5), cpm: cell(6),
      platform_leads: cell(5), leads: cell(2), qualified: cell(0), cpl: cell(150), cost_per_qualified: cell(null, 'zero_denominator'),
    } }],
  }),
  useAdHierarchy: (level: string) => ({
    isLoading: false,
    data: level === 'ad_set' || level === 'account' ? [{ level, id: null, name: null, state: level === 'account' ? 'needs_connection' : 'missing', leads: 2, registrations: null, duplicates: null, href: '/leads?x' }]
      : [{ level, id: 'X', name: level, state: 'native', leads: 2, registrations: 3, duplicates: 1, href: '/leads?y' }],
  }),
  useAdDiscovery: () => ({
    data: {
      unqualified_sources: [{ source: 'snapchat', family: 'snapchat', leads: 12, qualified: 0, qualified_share: 0, workspace_share: 50, lost: 0, href: '/leads?z' }],
      content: [{ creative_id: 'CR1', name: 'محتوى', format: 'video', ads: 2, leads: 4, qualified: 1, fatigue: null, fatigue_reason: 'too_little_data', href: '/leads?c' }],
      origin_split: { total: 10, attributed: { count: 6, classes: [], href: '/leads?a' }, direct: { count: 2, classes: [], href: '/leads?d' }, unknown: { count: 2, classes: [], href: '/leads?u' } },
    },
  }),
}))

function mount(ui: React.ReactNode, path = '/') {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['campaigns.view', 'analytics.view'] } as never })
  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter initialEntries={[path]}><Routes><Route path="/ads/:source/:adId" element={ui} /><Route path="/" element={ui} /></Routes></MemoryRouter></QueryClientProvider>)
}

describe('single ad page', () => {
  it('shows figures, a dash with its reason where there is none, and absent chain steps as dashes', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(screen.getByTestId('ad-kpi-cost_per_qualified-value').textContent).toBe('—')
    expect(screen.getByTestId('ad-kpi-qualified-value').textContent).toContain('0')
    expect(screen.getByTestId('ad-kpi-cost_per_qualified').querySelector('[title*="لا مقام"]')).not.toBeNull()
    const chain = screen.getByTestId('ad-chain')
    const setRow = within(chain).getByTestId('ad-chain-ad_set')
    expect(setRow.textContent).toContain('—')
    expect(within(chain).getByTestId('ad-chain-account').textContent).toContain('يحتاج ربط')
  })

  it('keeps the platform claim beside, not inside, what we received', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(screen.getByTestId('ad-claim').textContent).toContain('5')
    expect(screen.getByTestId('ad-claim').textContent).toContain('2')
  })
})

describe('discovery panel', () => {
  it('keeps direct apart from unknown and names the unqualified source and the shared content', () => {
    mount(<DiscoveryPanel days={30} />)
    const split = screen.getByTestId('origin-split')
    expect(within(split).getByText('مباشر')).toBeTruthy()
    expect(within(split).getByText('مجهول')).toBeTruthy()
    expect(screen.getAllByTestId('unqualified-source')).toHaveLength(1)
    expect(screen.getAllByTestId('shared-content-row')).toHaveLength(1)
  })
})
