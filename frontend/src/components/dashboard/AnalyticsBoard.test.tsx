import { fireEvent, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import type { CampaignQualityRow, DashboardData, User } from '@/types/api'
import { AnalyticsBoard } from './AnalyticsBoard'
import { analyticsRows, platformsOf, velocityScale } from './analyticsMath'

const row = (over: Partial<CampaignQualityRow>): CampaignQualityRow => ({
  platform: 'meta', campaign: 'c', leads: 10, contacted: 8, replied: 5, qualified: 4, hot: 1, appointments: 2, won: 1, lost: 1,
  contact_rate: 80, reply_rate: 50, qualification_rate: 40, appointment_rate: 20, win_rate: 10,
  spend: null, cost_per_lead: null, cost_per_qualified: null, revenue: null, roas: null, ...over,
} as CampaignQualityRow)

const rows = [
  row({ platform: 'meta', campaign: 'Alpha', leads: 10, qualified: 4, spend: 100, cost_per_lead: 10 }),
  row({ platform: 'meta', campaign: 'Beta', leads: 30, qualified: 3, spend: null }),
  row({ platform: 'tiktok', campaign: 'Gamma', leads: 20, qualified: 10, qualification_rate: 50 }),
  row({ platform: 'snapchat', campaign: 'Idle', leads: 0, qualified: 0 }),
]

const data = {
  velocity: [
    { step: 'to_contact', median_hours: 0.5, count: 12 },
    { step: 'to_qualify', median_hours: null, count: 0 },
    { step: 'to_win', median_hours: 48, count: 3 },
  ],
  quality: [{ key: 'hot', count: 3, share: 30 }, { key: 'warm', count: 7, share: 70 }, { key: 'cold', count: 0, share: 0 }],
} as unknown as DashboardData

const asUser = (permissions: string[]) =>
  useAuth.setState({ user: { id: 'u', role: 'manager', permissions } as unknown as User })

describe('analytics math', () => {
  it('lists only platforms that have leads', () => {
    expect(platformsOf(rows)).toEqual(['meta', 'tiktok'])
  })

  it('narrows by platform and drops campaigns without leads', () => {
    expect(analyticsRows(rows, { platform: 'meta', by: 'campaign' }).map((r) => r.name)).toEqual(['Alpha', 'Beta'])
    expect(analyticsRows(rows, { platform: '', by: 'campaign' })).toHaveLength(3)
  })

  it('sums per platform, recomputes the rate from the sums, and keeps an uncosted platform at null', () => {
    const meta = analyticsRows(rows, { platform: '', by: 'platform' }).find((r) => r.key === 'meta')!
    expect(meta.values.leads).toBe(40)
    expect(meta.values.qualification_rate).toBeCloseTo(17.5, 5)
    // Only one of its two campaigns was costed: the sum is that cost, per the 40 leads.
    expect(meta.values.spend).toBe(100)
    const tiktok = analyticsRows(rows, { platform: '', by: 'platform' }).find((r) => r.key === 'tiktok')!
    expect(tiktok.values.spend).toBeNull()
    expect(tiktok.values.cpl).toBeNull()
  })

  it('scales velocity bars only from measured steps', () => {
    expect(velocityScale(data.velocity)).toBe(48)
    expect(velocityScale([{ median_hours: null, count: 0 }])).toBeNull()
    expect(velocityScale([{ median_hours: 5, count: 0 }])).toBeNull()
  })
})

describe('the analytics board', () => {
  beforeEach(() => asUser(['analytics.view', 'leads.view']))

  it('opens on speed, shows an unmeasured step as a dash and never as zero', () => {
    renderWithProviders(<AnalyticsBoard data={data} campaigns={rows} loading={false} />)

    expect(screen.getByTestId('analytics-board')).toBeInTheDocument()
    expect(screen.getByTestId('velocity-to_qualify-value')).toHaveTextContent('—')
    expect(screen.getByTestId('velocity-to_contact-value')).not.toHaveTextContent('—')
  })

  it('switches to campaigns, filters by platform chip and groups by platform', () => {
    renderWithProviders(<AnalyticsBoard data={data} campaigns={rows} loading={false} />)

    fireEvent.click(screen.getByTestId('analytics-view-campaigns'))
    expect(screen.getByTestId('analytics-campaigns')).toBeInTheDocument()
    expect(screen.getByTestId('ranked-row-meta:Alpha')).toBeInTheDocument()

    fireEvent.click(screen.getByTestId('analytics-platform-tiktok'))
    expect(screen.queryByTestId('ranked-row-meta:Alpha')).toBeNull()
    expect(screen.getByTestId('ranked-row-tiktok:Gamma')).toBeInTheDocument()

    fireEvent.click(screen.getByTestId('analytics-platform-tiktok'))
    fireEvent.click(screen.getByTestId('analytics-by-platform'))
    expect(screen.getByTestId('ranked-row-meta')).toBeInTheDocument()
  })

  it('shows the quality ring from hot, warm and cold, skipping the empty one', () => {
    renderWithProviders(<AnalyticsBoard data={data} campaigns={rows} loading={false} />)

    fireEvent.click(screen.getByTestId('analytics-view-quality'))
    expect(screen.getByTestId('ranked-row-hot')).toBeInTheDocument()
    expect(screen.queryByTestId('ranked-row-cold')).toBeNull()
  })

  it('offers no campaign views to somebody who cannot read reports', () => {
    asUser([])
    renderWithProviders(<AnalyticsBoard data={data} campaigns={null} loading={false} />)

    expect(screen.getByTestId('analytics-view-speed')).toBeInTheDocument()
    expect(screen.queryByTestId('analytics-view-campaigns')).toBeNull()
    expect(screen.queryByTestId('analytics-view-map')).toBeNull()
  })
})
