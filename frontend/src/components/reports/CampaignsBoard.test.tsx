import { render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { CampaignsBoard } from './CampaignsBoard'
import type { CampaignQualityRow } from '@/types/api'

const row = (campaign: string, platform: string, leads: number, spend: number | null): CampaignQualityRow => ({
  platform, campaign, leads, contacted: 0, replied: 0, qualified: leads / 2, hot: 0, appointments: 0, won: 1, lost: 0,
  contact_rate: 0, reply_rate: 0, qualification_rate: 50, appointment_rate: 0, win_rate: 0,
  spend, cost_per_lead: null, cost_per_qualified: null, revenue: null, roas: null,
})

describe('CampaignsBoard', () => {
  beforeEach(() => { HTMLElement.prototype.scrollTo = vi.fn() })

  it('ranks campaigns on the shared board and hides spend when nobody entered it', () => {
    render(<CampaignsBoard currency="SAR" rows={[row('Alpha', 'tiktok', 10, null), row('Beta', 'meta', 4, null)]} />)
    expect(screen.getByTestId('campaigns-board')).toBeTruthy()
    expect(screen.getByTestId('ranked-row-tiktok-Alpha')).toBeTruthy()
    expect(screen.queryByText('الإنفاق')).toBeNull()
  })
})
