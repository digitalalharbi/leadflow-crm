import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import { ReportsPage } from './Reports'

const drivers = {
  speed: { matured_before: '2026-11-01', excluded: 0, buckets: [{ bucket: 'within_5m', leads: 10, won: 2, win_rate: 20 }, { bucket: 'never', leads: 0, won: 0, win_rate: null }] },
  score: { matured_before: '2026-11-01', bands: [{ band: 'high', leads: 5, won: 1, win_rate: 20 }] },
}

describe('conversion drivers on one ring and ranked board', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    useAuth.setState({ subscription: { features: ['advanced_reports'] } as never })
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => Promise.resolve(url === '/reports/drivers' ? drivers : { items: [], filters: { projects: [], users: [] }, data: [] }) as never)
  })

  it('switches between speed and score inside one component', async () => {
    renderWithProviders(<ReportsPage />)
    fireEvent.click(screen.getByTestId('group-performance'))
    fireEvent.click(screen.getByTestId('tab-drivers'))
    const board = await screen.findByTestId('drivers-board')
    expect(board.querySelector('[data-testid="drivers-ranked"]')).not.toBeNull()
    expect(screen.queryByTestId('drivers-speed')).toBeNull()
    fireEvent.click(screen.getByTestId('drivers-dim-score'))
    expect(board.querySelector('[data-testid="drivers-ranked"]')).not.toBeNull()
  })
})
