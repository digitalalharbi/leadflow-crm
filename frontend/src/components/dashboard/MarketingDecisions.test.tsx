import { describe, expect, it } from 'vitest'
import { MIN_LEADS, marketingDecisions } from '@/components/dashboard/MarketingDecisions'
import type { CampaignQualityRow } from '@/types/api'

const row = (campaign: string, o: Partial<CampaignQualityRow>): CampaignQualityRow => ({
  platform: 'meta', campaign, leads: 50, contacted: 40, replied: 10, qualified: 20, hot: 5, appointments: 2, won: 1, lost: 3,
  contact_rate: 80, reply_rate: 25, qualification_rate: 40, appointment_rate: 4, win_rate: 2, spend: null, cost_per_lead: null, ...o,
} as CampaignQualityRow)

describe('marketingDecisions', () => {
  it('ranks only campaigns with enough leads and never invents a cost', () => {
    const out = marketingDecisions([
      row('صغيرة', { leads: MIN_LEADS - 1, qualification_rate: 0, contact_rate: 0 }),
      row('ضعيفة', { qualification_rate: 5 }),
      row('جيدة', { qualification_rate: 60 }),
    ])
    expect(out.find((d) => d.key === 'weak_quality')?.row.campaign).toBe('ضعيفة')
    expect(out.some((d) => d.row.campaign === 'صغيرة')).toBe(false)
    expect(out.some((d) => d.key === 'costly')).toBe(false)
  })

  it('picks the costliest among costed campaigns only', () => {
    const out = marketingDecisions([row('أ', { cost_per_lead: 10 }), row('ب', { cost_per_lead: 40 }), row('ج', {})])
    expect(out.find((d) => d.key === 'costly')?.row.campaign).toBe('ب')
  })

  it('is empty without data', () => {
    expect(marketingDecisions(null)).toEqual([])
  })
})
