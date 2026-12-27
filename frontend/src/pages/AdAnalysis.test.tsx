import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AdAnalysisPage } from './AdAnalysis'
import { DiscoveryPanel } from '@/components/campaigns/ad/DiscoveryPanel'
import { useAuth } from '@/stores/auth'

const longName = 'إعلان طويل الاسم جدًا يتجاوز عرض الشاشة الصغيرة بكثير ولا ينتهي هنا أبدًا'
const cell = (value: number | null, reason: string | null = null) => ({ value, reason })

vi.mock('@/features/adHierarchy', () => ({
  useAdDetail: () => ({ data: { id: 'A1', name: 'x', status: 'active', platform: 'meta', campaign: { id: 'C', name: 'ح', objective: null, status: 'active' }, ad_set: null, account: null, preview: { format: 'video', headline: 'عنوان', body: null, call_to_action: 'SIGN_UP', media_url: null, thumbnail_url: null }, budget: { daily: 50, lifetime: null, currency: 'SAR', spent_to_date: null, remaining: null }, schedule: { starts_at: null, ends_at: null }, daily: [], availability: { reach: { api: 'api', stored: false, state: 'available_not_stored' }, frequency: { api: 'api', stored: false, state: 'available_not_stored' }, video_views: { api: 'api', stored: false, state: 'available_not_stored' }, video_quartiles: { api: 'api', stored: false, state: 'available_not_stored' }, video_completion: { api: 'api', stored: false, state: 'available_not_stored' }, avg_watch_time: { api: 'no', stored: false, state: 'not_provided' }, bid_strategy: { api: 'api', stored: false, state: 'available_not_stored' } }, availability_basis: 'x' } }),
  useAdKpis: () => ({
    isLoading: false,
    data: [{ id: 'u', external_id: 'A1', name: longName, level: 'ad', kpis: {
      spend: cell(300), impressions: cell(50000), clicks: cell(600), ctr: cell(1.2), cpc: cell(0.5), cpm: cell(6),
      platform_leads: cell(5), leads: cell(2), qualified: cell(0), cpl: cell(150), cost_per_qualified: cell(null, 'zero_denominator'), lost: cell(3), reach: cell(null, 'available_not_stored'), frequency: cell(null, 'available_not_stored'), contacted: cell(2), opportunities: cell(1), visits: cell(0), reservations: cell(null, 'no_leads'), won: cell(0),
    }, breakdown: { lost_reasons: [{ key: 'price', label: 'السعر', count: 2 }, { key: 'unspecified', label: null, count: 1 }], last_outcomes: [{ outcome: 'no_answer', count: 1 }] } }],
  }),
  useAdHierarchy: (level: string) => ({
    isLoading: false,
    data: level === 'ad_set' || level === 'account' ? [{ level, id: null, name: null, state: level === 'account' ? 'needs_connection' : 'missing', leads: 2, registrations: null, duplicates: null, href: '/leads?x' }]
      : [{ level, id: 'X', name: level, state: 'native', leads: 2, registrations: 3, duplicates: 1, href: '/leads?y', quality: { contacted: 2, qualified: 1, opportunities: 1, visits: 0, reservations: 0, won: 0, lost: 1 } }],
  }),
  useAdAttribution: () => ({ data: { unique: { count: 6, href: '/leads?u' }, registrations: 5, duplicates: 1, classes: { verified: { count: 3, href: '/leads?v' }, inferred: { count: 1, href: '/leads?i' }, unattributed: { count: 1, href: '/leads?n' }, none: { count: 1, href: '/leads?z' } } } }),
  useAdContentTraits: () => ({ data: { format: [{ value: 'video', ads: 2, leads: 5, qualified: 2, qualified_rate: 40, href: '/leads?t' }, { value: 'image', ads: 1, leads: 0, qualified: 0, qualified_rate: null, href: '/leads?u' }], cta: [], length: [] } }),
  useAdDiscovery: (_d: number, compare?: boolean) => ({
    data: {
      unqualified_sources: [{ source: 'snapchat', family: 'snapchat', leads: 12, qualified: 0, qualified_share: 0, workspace_share: 50, lost: 0, href: '/leads?z' }],
      content: [{ creative_id: 'CR1', name: 'محتوى', format: 'video', ads: 2, leads: 4, qualified: 1, fatigue: null, fatigue_reason: 'too_little_data', href: '/leads?c', attribution: { verified: { count: 1, href: '/leads?v' }, inferred: { count: 2, href: '/leads?i' }, unattributed: { count: 1, href: '/leads?n' }, none: { count: 0, href: '/leads?z' } }, by_platform: [{ platform: 'meta', ads: 1, claimed: 7, received: 3 }, { platform: 'tiktok', ads: 1, claimed: null, received: 1 }], asset_claims: { value: null, reason: 'not_stored_per_asset' } }],
      ...(compare ? { previous: { origin_split: { attributed: 3, direct: 2, unknown: 0, total: 5 } } } : {}),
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

describe('content comparison', () => {
  it('lists what is stored with a dash where nobody came, and links only a row that has leads', () => {
    mount(<DiscoveryPanel days={30} />)
    const rows = screen.getAllByTestId('trait-row')
    expect(rows).toHaveLength(2)
    expect(rows[0].textContent).toContain('فيديو')
    expect(rows[0].querySelector('a')?.getAttribute('href')).toBe('/leads?t')
    expect(rows[1].textContent).toContain('—')
    expect(rows[1].querySelector('a')).toBeNull()
  })
})

describe('export', () => {
  it('puts an export beside the discovery list', () => {
    mount(<DiscoveryPanel days={30} />)
    expect(screen.getByTestId('discovery-export')).toBeTruthy()
  })
})

describe('previous period', () => {
  it('has no pill and no previous request until the comparison is on, then a pill per figure', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(within(screen.getByTestId('ad-kpi-strip')).queryAllByTestId('change-pill')).toHaveLength(0)
    fireEvent.click(within(screen.getByTestId('ad-compare')).getByText('الفترة السابقة'))
    expect(within(screen.getByTestId('ad-kpi-strip')).getAllByTestId('change-pill').length).toBeGreaterThan(0)
  })

  it('compares the origin split from raw counts; an empty earlier window is a dash, never a zero change', () => {
    mount(<DiscoveryPanel days={30} compare />)
    const pills = within(screen.getByTestId('origin-split')).getAllByTestId('change-pill')
    expect(pills).toHaveLength(3)
    expect(pills[0].textContent).toContain('100') // 6 against 3 is +100%
    expect(pills[2].getAttribute('data-kind')).toBe('none') // unknown 2 against 0 is not computable, so a dash
    mount(<DiscoveryPanel days={30} />)
  })
})

describe('absent platform fields', () => {
  it('shows reach and frequency as a dash with the reason, never a number', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(screen.getByTestId('ad-kpi-reach-value').textContent).toBe('—')
    expect(screen.getByTestId('ad-kpi-frequency-value').textContent).toBe('—')
    expect(screen.getByTestId('ad-kpi-reach').querySelector('[title*="لا نحفظه"]')).not.toBeNull()
  })
})

describe('ad quality by level', () => {
  it('shows each level with its steps as counts that open lists, and a dash where there is no figure', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(screen.getByTestId('ad-quality-ad').textContent).toContain('2')
    const link = screen.getByTestId('ad-quality-ad-opportunities')
    expect(link.getAttribute('href')).toContain('funnel=opportunity')
    expect(link.getAttribute('href')).toContain('hier%5Bad%5D=A1')
    expect(screen.getByTestId('ad-quality-ad-reservations').textContent).toContain('—')
    // A zero is a real count with no list to open; the level with no kpi row is a dash.
    expect(screen.getByTestId('ad-quality-ad-visits').tagName).toBe('SPAN')
    expect(screen.getByTestId('ad-quality-campaign').textContent).toContain('—')
    expect(screen.queryByTestId('ad-quality-ad_set')).toBeNull()
    // Content comes from the hierarchy row's own funnel steps and opens its list too.
    expect(screen.getByTestId('ad-quality-content-qualified').getAttribute('href')).toContain('hier%5Bcontent%5D=X')
    expect(screen.getByTestId('ad-quality-form').textContent).toContain('2')
  })
})

describe('ad attribution', () => {
  it('shows what arrived, the unique people and the evidence split that adds up to them', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(screen.getByTestId('attr-registrations').textContent).toContain('5')
    expect(screen.getByTestId('attr-unique').textContent).toContain('6')
    const parts = ['verified', 'inferred', 'unattributed', 'none'].map((k) => Number(screen.getByTestId(`attr-${k}`).textContent?.match(/\d+/g)?.pop()))
    expect(parts.reduce((a, b) => a + b, 0)).toBe(6)
  })
})

describe('ad breakdown', () => {
  it('splits the lost figure by reason and shows the last call outcome, without a second number', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    const rows = screen.getAllByTestId('ad-lost-reason')
    expect(rows).toHaveLength(2)
    expect(rows[0].textContent).toContain('السعر')
    expect(rows[0].textContent).toContain('67%')
    expect(rows[1].textContent).toContain('بدون سبب مسجّل')
    expect(screen.getByTestId('ad-last-outcome').textContent).toContain('ما ردّ')
  })
})

describe('ad preview and detail sheet', () => {
  it('shows the creative in one block and opens the detail with a dash for what is not kept', () => {
    mount(<AdAnalysisPage />, '/ads/meta/A1')
    expect(screen.getByTestId('ad-preview').textContent).toContain('عنوان')
    fireEvent.click(screen.getByTestId('ad-preview'))
    expect(screen.getByTestId('ad-detail-sheet')).toBeTruthy()
    expect(screen.getByTestId('ad-budget').textContent).toContain('50')
    expect(screen.getByTestId('ad-schedule').textContent).toContain('—')
    expect(screen.getAllByTestId('ad-availability-row')).toHaveLength(7)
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

  it('splits one content by attribution that adds up, and keeps each platform claim apart with a dash where none was sent', () => {
    mount(<DiscoveryPanel days={30} />)
    const d = screen.getByTestId('content-detail')
    const sum = ['verified', 'inferred', 'unattributed', 'none'].reduce((n, k) => n + Number(within(d).getByTestId(`content-attr-${k}`).textContent?.match(/\d+/g)?.pop()), 0)
    expect(sum).toBe(4)
    const claims = within(d).getAllByTestId('content-claim')
    expect(claims).toHaveLength(2)
    expect(claims[0].textContent).toContain('7')
    expect(claims[1].textContent).toContain('—')
    expect(within(d).getByTestId('content-asset-claims').textContent).toContain('—')
  })
})
