import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const row = (name: string, over: Record<string, unknown> = {}) => ({
  user_id: name, name, leads: 20, contacted: 15, replied: 9, qualified: 8, hot: 2, appointments: 4, won: 2, lost: 1,
  contact_rate: 75, reply_rate: 60, qualification_rate: 40, appointment_rate: 50, win_rate: 10, avg_first_contact_seconds: null, ...over,
})

vi.mock('@/features/conversations', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/conversations')>()),
  fetchSalesTeam: vi.fn((filters: Record<string, unknown>) => Promise.resolve({ rows: filters.date_from === '2026-11-21' ? [row('a', { leads: 10, won: 1 })] : [row('a'), row('b', { leads: 5, won: 0 })] })),
}))

import { TeamBoard } from './TeamBoard'

describe('TeamBoard', () => {
  beforeEach(async () => { HTMLElement.prototype.scrollTo = vi.fn(); await i18n.changeLanguage('ar') })

  it('puts the team on the three boards: funnel, ring and ranked people, this period against the last', async () => {
    renderWithProviders(<TeamBoard filters={{ date_from: '2026-12-01', date_to: '2026-12-10' }} translateError={() => ''} />)
    await waitFor(() => expect(screen.getByTestId('team-funnel')).toBeInTheDocument())
    expect(screen.getByTestId('team-board')).toBeInTheDocument()
    expect(screen.getByTestId('ranked-row-b')).toBeInTheDocument()
    // The rates are not parts of a whole: they never feed the ring.
    fireEvent.click(screen.getByTestId('ranked-metric-win_rate'))
    expect(screen.getByTestId('ranked-total').textContent).toBe('—')
    await waitFor(() => expect(screen.getByTestId('trend-leads-now').textContent).toContain('25'))
  })

  it('has no before to compare with when the period is open-ended', async () => {
    renderWithProviders(<TeamBoard filters={{}} translateError={() => ''} />)
    await waitFor(() => expect(screen.getByTestId('team-board')).toBeInTheDocument())
    expect(screen.queryByTestId('team-trends')).toBeNull()
  })
})
