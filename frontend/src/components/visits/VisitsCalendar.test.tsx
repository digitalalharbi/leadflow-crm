import { describe, expect, it } from 'vitest'
import { countByDay, monthGrid, weekOf } from './VisitsCalendar'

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

describe('the visits calendar month', () => {
  it('covers the whole month in full Sunday-first weeks', () => {
    const weeks = monthGrid(new Date(2027, 1, 10)) // February 2027
    expect(weeks.every((w) => w.length === 7 && w[0]?.getDay() === 0)).toBe(true)
    const days = weeks.flat()
    expect(days.some((d) => d.getMonth() === 1 && d.getDate() === 1)).toBe(true)
    expect(days.some((d) => d.getMonth() === 1 && d.getDate() === 28)).toBe(true)
    expect(new Set(days.map((d) => d.getTime())).size).toBe(days.length)
    expect(weeks.length).toBeLessThanOrEqual(6)
  })

  it('counts visits per local day and status, and skips a visit with no time', () => {
    const counts = countByDay([
      { id: '1', at: new Date(2027, 1, 3, 10).toISOString(), status: 'confirmed' },
      { id: '2', at: new Date(2027, 1, 3, 15).toISOString(), status: 'confirmed' },
      { id: '3', at: new Date(2027, 1, 3, 16).toISOString(), status: 'no_show' },
      { id: '4', at: null, status: 'requested' },
    ])
    expect(counts.get('2027-02-03')).toEqual({ confirmed: 2, no_show: 1 })
    expect(counts.size).toBe(1)
  })
})
