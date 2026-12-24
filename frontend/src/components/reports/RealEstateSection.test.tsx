import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { RealEstateBody } from './RealEstateSection'
import type { RealEstateReportData } from '@/features/reportShares'

const data = (over: Partial<RealEstateReportData> = {}): RealEstateReportData => ({
  funnel: { leads: 10, qualified: 6, appointment: 4, visit: 3, reservation: 1, won: 1 },
  rates: {},
  costs: { visit_booked: { value: null, reason: 'no_spend' }, visit_done: { value: null, reason: 'no_spend' }, reservation: { value: null, reason: 'no_spend' }, sale: { value: null, reason: 'no_spend' } },
  sources: [],
  projects: [{ name: 'Project A', leads: 10, qualified: 6, visits_booked: 4, visits_done: 3, reservations: 1, sales: 1 }],
  unit_types: [{ unit_type: '3BR', leads: 5, qualified: 3, visits_done: 2, reservations: 1, sales: 1 }],
  stage_days: [{ stage: 'new', median_days: 1.5, n: 4 }],
  stalled: [{ stage: 'new', open: 3, stalled: 2 }],
  losses: { total: 0, rows: [] },
  money: { reservations: { open: 1, converted: 0, lapsed: 0 }, sales: 1 },
  stall_days: 7,
  ...over,
})

const ctx = { money: (v: number | null | undefined) => `SAR ${v}`, num: (v: number | null | undefined) => String(v) }

describe('the real-estate report', () => {
  it('shows a dash with the reason, never a zero, when no spend was recorded', () => {
    render(<RealEstateBody d={data()} ctx={ctx} />)
    expect(screen.getByTestId('re-cost-reason')).toBeTruthy()
    expect(screen.queryByText('SAR 0')).toBeNull()
  })

  it('has no revenue or reservation value rows when the viewer may not see money', () => {
    render(<RealEstateBody d={data()} ctx={ctx} />)
    expect(screen.queryByTestId('re-revenue')).toBeNull()
    expect(screen.queryByTestId('re-reserved')).toBeNull()
  })

  it('keeps reservation value and revenue as two separate figures', () => {
    render(<RealEstateBody d={data({ money: { reservations: { open: 1, converted: 0, lapsed: 0 }, sales: 1, reserved_value: 900000, revenue: null } })} ctx={ctx} />)
    expect(screen.getByTestId('re-reserved').textContent).toBe('SAR 900000')
    expect(screen.getByTestId('re-revenue').textContent).toBe('—')
  })

  it('shows the confirmed cost and revenue apart from the derived money, and a dash when nothing was confirmed', () => {
    const { rerender } = render(<RealEstateBody d={data({ confirmed: { cost: { entries: 2, total: 20000, reason: null, per: { sale: 20000, visit_done: null } }, revenue: { entries: 1, total: 700000, reason: null } } })} ctx={ctx} />)
    expect(screen.getByTestId('re-confirmed-cost').textContent).toBe('SAR 20000')
    expect(screen.getByTestId('re-confirmed-revenue').textContent).toBe('SAR 700000')
    expect(screen.getByTestId('re-confirmed-per-sale').textContent).toBe('SAR 20000')
    expect(screen.getByTestId('re-confirmed-per-visit_done').textContent).toBe('—')

    rerender(<RealEstateBody d={data({ confirmed: { cost: { entries: 0, total: null, reason: 'no_entries' }, revenue: { entries: 0, total: null, reason: 'no_entries' } } })} ctx={ctx} />)
    expect(screen.getByTestId('re-confirmed-cost').textContent).toBe('—')
    expect(screen.getByTestId('re-confirmed-revenue').textContent).toBe('—')
  })

  it('has no confirmed card for a viewer who may see neither cost nor revenue', () => {
    render(<RealEstateBody d={data()} ctx={ctx} />)
    expect(screen.queryByTestId('re-confirmed')).toBeNull()
  })
})
