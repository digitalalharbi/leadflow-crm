import { screen, within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { SourceQualityList } from './ChainSections'

const row = (source: string, leads: number, qualified: number, extra = {}) => ({ source, leads, qualified, interested: 0, visit: 0, reservation: 0, won: 0, ...extra })

describe('SourceQualityList', () => {
  it('flags a source only against the workspace\'s own rate and only with enough leads', () => {
    renderWithProviders(<SourceQualityList rows={[row('meta', 100, 40), row('tiktok', 100, 5, { lost: 60, lost_reasons: [{ key: 'price', label: 'السعر', count: 40 }] }), row('snapchat', 4, 0)]} />)
    const rows = screen.getAllByTestId('source-quality-row')
    expect(rows).toHaveLength(3)
    expect(rows[0].getAttribute('data-tone')).toBe('neutral')
    expect(rows[1].getAttribute('data-tone')).toBe('warn')
    expect(within(rows[1]).getByText(/السعر/)).toBeTruthy()
    // four leads is noise, not a verdict
    expect(rows[2].getAttribute('data-tone')).toBe('neutral')
  })

  it('shows nothing when there are no leads', () => {
    renderWithProviders(<SourceQualityList rows={[row('meta', 0, 0)]} />)
    expect(screen.queryByTestId('source-quality')).toBeNull()
  })
})
