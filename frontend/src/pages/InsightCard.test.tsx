import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { InsightCard } from './Campaigns'
import type { Insight } from '@/features/campaigns'

const insight = (rate: number | null) => ({ key: 'no_qualified', tone: 'warn', campaign: { id: 'c1', name: 'حملة', leads: 12, qualified_rate: rate } }) as unknown as Insight

describe('campaign insight card', () => {
  it('shows a rate that exists, and a dash for one with no base, never a made-up 0%', () => {
    renderWithProviders(<InsightCard insight={insight(8)} />)
    expect(screen.getByTestId('insight-no_qualified').textContent).toContain('8%')
  })

  it('has no zero percent when the rate is absent', () => {
    renderWithProviders(<InsightCard insight={insight(null)} />)
    const text = screen.getByTestId('insight-no_qualified').textContent ?? ''
    expect(text).toContain('—')
    expect(text).not.toContain('0%')
  })
})
