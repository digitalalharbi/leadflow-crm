import { describe, expect, it } from 'vitest'
import { quickTime, toLocalInput } from './quickTimes'

describe('quickTime', () => {
  const from = new Date(2026, 11, 23, 15, 30)

  it('is always in the future', () => {
    for (const key of ['hours3', 'tomorrow', 'days3', 'week'] as const) {
      expect(quickTime(key, from).getTime()).toBeGreaterThan(from.getTime())
    }
  })

  it('moves by the hours and days it names', () => {
    expect(quickTime('hours3', from).getHours()).toBe(18)
    expect(quickTime('tomorrow', from).getDate()).toBe(24)
    expect(quickTime('tomorrow', from).getHours()).toBe(9)
    expect(quickTime('days3', from).getDate()).toBe(26)
    expect(quickTime('week', from).getDate()).toBe(30)
  })

  it('writes a datetime-local value in the device clock', () => {
    expect(toLocalInput(new Date(2026, 0, 5, 9, 5))).toBe('2026-01-05T09:05')
  })
})
