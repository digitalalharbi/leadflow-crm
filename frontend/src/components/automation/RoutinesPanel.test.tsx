import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { RoutinesPanel } from './CentrePanels'

const rows = vi.hoisted(() => ({
  routines: [
    { key: 'hourly_sync', kind: 'system', cadence: 'hourly', last_run_at: null, status: 'not_run', agent: null },
    { key: 'weekly_report', kind: 'agent', cadence: '0 9 * * 1', last_run_at: null, status: 'failed', agent: 'campaign', is_active: true },
  ],
}))

vi.mock('@/lib/api', () => ({ apiGet: vi.fn().mockResolvedValue(rows), apiPost: vi.fn(), apiPatch: vi.fn() }))

describe('RoutinesPanel', () => {
  it('draws each routine as a card in its state tone; an agent routine has a switch big enough to tap, a system one has none', async () => {
    renderWithProviders(<RoutinesPanel />)
    expect(await screen.findByTestId('routine-weekly_report')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('routine-hourly_sync')).toHaveAttribute('data-tone', 'neutral')
    expect(screen.getByTestId('toggle-routine-weekly_report')).toHaveClass('size-7')
    expect(screen.queryByTestId('toggle-routine-hourly_sync')).toBeNull()
  })
})
