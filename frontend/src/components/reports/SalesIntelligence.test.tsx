import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as perf from '@/features/salesPerformance'
import { renderWithProviders } from '@/test/utils'
import { SalesIntelligence } from './SalesIntelligence'

const rep = (rank: number, name: string, over = {}) => ({ rank, id: `u${rank}`, name, leads: 30, volume_share: 50, small_sample: false, response_minutes: 5, contact_rate: 80, sla_compliance: 90, interested_rate: 40, visit_rate: 20, reservation_rate: 10, close_rate: null, follow_up_completion: 70, won: 3, visits: 4, reservations: 1, won_vs_expected: 2, ...over })

describe('team intelligence is one ring and ranked board', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    vi.spyOn(perf, 'useSalesPerformance').mockReturnValue({ isLoading: false, data: { team: { close_rate: 10, contact_rate: 80, sla_compliance: 90, sla_target_minutes: 15, leads: 60 }, reps: [rep(1, 'مندوب أ'), rep(2, 'مندوب ب', { small_sample: true, close_rate: 5 })] } } as never)
  })

  it('shows team marks over one board whose chips switch the measure, a missing rate stays a dash', () => {
    renderWithProviders(<SalesIntelligence />)
    expect(screen.getByTestId('si-close-value').textContent).toBe('10%')
    fireEvent.click(screen.getByTestId('ranked-metric-close_rate'))
    expect(screen.getByTestId('ranked-list').textContent).toContain('—')
    expect(screen.queryByTestId('si-heat')).toBeNull()
  })
})
