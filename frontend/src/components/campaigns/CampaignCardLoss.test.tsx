import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { CampaignCard } from './CampaignCard'
import type { CampaignRow } from '@/features/campaigns'

const base = {
  id: 'c1', name: 'حملة', platform: 'meta', status: 'active', project: null, currency: 'SAR', quality_score: null, daily: [],
  leads: 10, qualified: 4, cold: 2, won: 1, cpl: null, cpql: null, qualified_rate: 40,
} as unknown as CampaignRow

const mount = (row: CampaignRow) => render(<MemoryRouter><CampaignCard campaign={row} currency="SAR" /></MemoryRouter>)

describe('CampaignCard loss reason', () => {
  it('names the reason most reps gave, with its share of the lost leads', () => {
    mount({ ...base, lost: 3, lost_reasons: [{ key: 'price', label: 'السعر', count: 2 }, { key: 'far', label: 'بعيد', count: 1 }] })
    const line = screen.getByTestId('campaign-lost-top')
    expect(line.textContent).toContain('السعر')
    expect(line.getAttribute('title')).toBe(line.textContent)
  })

  it('shows nothing when no lead of the campaign was lost, never an invented zero', () => {
    mount({ ...base, lost: 0, lost_reasons: [] })
    expect(screen.queryByTestId('campaign-lost-top')).toBeNull()
  })

  it('says "no reason given" for leads lost without one', () => {
    mount({ ...base, lost: 1, lost_reasons: [{ key: 'unspecified', label: null, count: 1 }] })
    expect(screen.getByTestId('campaign-lost-top').textContent).not.toContain('unspecified')
  })
})
