import { describe, expect, it } from 'vitest'
import { weekOf } from './VisitsCalendar'

describe('the visits calendar week', () => {
  it('starts on Sunday and covers seven distinct days', () => {
    const week = weekOf(new Date(2027, 0, 6)) // a Wednesday
    expect(week).toHaveLength(7)
    expect(week[0]?.getDay()).toBe(0)
    expect(week[6]?.getDay()).toBe(6)
    expect(new Set(week.map((d) => d.getDate())).size).toBe(7)
  })

  it('keeps a Sunday in its own week', () => {
    expect(weekOf(new Date(2027, 0, 3))[0]?.getDate()).toBe(3)
  })
})
