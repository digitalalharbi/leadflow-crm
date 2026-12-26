import { screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import type { DashboardData } from '@/types/api'
import { ResponseGauge } from './HomeBoard'

const data = (contacted: number, uncontacted: number, fast: number, median: number | null) => ({
  response_time: {
    contacted, uncontacted, median_seconds: median,
    buckets: [{ key: 'under_5', count: fast }, { key: 'over_30', count: contacted - fast }],
  },
}) as unknown as DashboardData

describe('ResponseGauge reads the whole inbox, not only who was reached', () => {
  it('does not read 100% while most leads are still waiting, and shows a dash for the median', () => {
    renderWithProviders(<ResponseGauge data={data(4, 96, 4, 12)} sla={null} />)
    expect(screen.getByTestId('sla-percent').textContent).toMatch(/4/)
    expect(screen.getByTestId('sla-percent').textContent).not.toMatch(/100/)
    expect(screen.getByTestId('response-median').textContent).toBe('—')
  })

  it('keeps the median once most of the inbox was reached', () => {
    renderWithProviders(<ResponseGauge data={data(90, 10, 80, 120)} sla={null} />)
    expect(screen.getByTestId('response-median').textContent).not.toBe('—')
  })
  it('shows the period count at once and opens the list for the same period, not a number that changes after the manager loads', () => {
    const sla = { breached_first_contact: 999, compliance: { percent: 50 } } as unknown as Parameters<typeof ResponseGauge>[0]['sla']
    renderWithProviders(<ResponseGauge data={data(40, 20, 30, 60)} sla={sla} listQuery="date_from=2026-11-26" />)
    const link = screen.getByTestId('sla-breached')
    expect(link.textContent).toMatch(/20/)
    expect(link.textContent).not.toMatch(/999/)
    expect(link.getAttribute('href')).toBe('/leads?contact=unattempted&date_from=2026-11-26')
  })
})
