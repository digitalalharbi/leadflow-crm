import { describe, expect, it } from 'vitest'
import { FUNNEL_STEPS } from './leads'

describe('funnel steps a lead list opens on', () => {
  it('include opportunity and contacted, which the server filters by, so those numbers open a matching list', () => {
    expect(FUNNEL_STEPS).toEqual(expect.arrayContaining(['contacted', 'qualified', 'interested', 'opportunity', 'booked', 'visit', 'reservation', 'won']))
  })
})
