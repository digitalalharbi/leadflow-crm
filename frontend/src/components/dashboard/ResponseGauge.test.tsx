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
})
