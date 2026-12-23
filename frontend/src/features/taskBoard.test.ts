import { describe, expect, it } from 'vitest'
import { countText, postponeTo } from './taskBoard'

describe('postponeTo', () => {
  const from = new Date(2026, 11, 23, 14, 30)

  it('moves an hour ahead from now', () => {
    expect(new Date(postponeTo('hour', from)).getTime() - from.getTime()).toBe(3_600_000)
  })

  it('puts later days at 10:00', () => {
    for (const [key, days] of [['tomorrow', 1], ['three', 3], ['week', 7]] as const) {
      const d = new Date(postponeTo(key, from))
      expect(d.getHours()).toBe(10)
      expect(d.getMinutes()).toBe(0)
      expect(Math.round((d.getTime() - new Date(2026, 11, 23, 10).getTime()) / 86_400_000)).toBe(days)
    }
  })
})

describe('countText', () => {
  it('shows a dash for an unknown count and a real zero for a measured one', () => {
    expect(countText(undefined)).toBe('—')
    expect(countText(0)).toBe('0')
    expect(countText(4)).toBe('4')
  })
})
