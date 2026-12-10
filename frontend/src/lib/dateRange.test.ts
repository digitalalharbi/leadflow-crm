import { describe, expect, it } from 'vitest'
import { presetRange, rangeKey } from './dateRange'

// Wednesday 2026-12-09, local time.
const now = new Date(2026, 11, 9, 14, 30)

describe('presetRange', () => {
  it('today and yesterday are one day', () => {
    expect(presetRange('today', now)).toEqual({ from: '2026-12-09', to: '2026-12-09' })
    expect(presetRange('yesterday', now)).toEqual({ from: '2026-12-08', to: '2026-12-08' })
  })

  it('the week starts on Sunday', () => {
    expect(presetRange('week', now)).toEqual({ from: '2026-12-06', to: '2026-12-09' })
    // On a Sunday the week is that day alone.
    expect(presetRange('week', new Date(2026, 11, 6))).toEqual({ from: '2026-12-06', to: '2026-12-06' })
  })

  it('this month runs to today, last month is whole', () => {
    expect(presetRange('month', now)).toEqual({ from: '2026-12-01', to: '2026-12-09' })
    expect(presetRange('lastMonth', now)).toEqual({ from: '2026-11-01', to: '2026-11-30' })
  })

  it('last month crosses the year', () => {
    expect(presetRange('lastMonth', new Date(2027, 0, 15))).toEqual({ from: '2026-12-01', to: '2026-12-31' })
  })

  it('this year runs from January to today', () => {
    expect(presetRange('year', now)).toEqual({ from: '2026-01-01', to: '2026-12-09' })
  })
})

describe('rangeKey', () => {
  it('names a preset, custom, or all', () => {
    expect(rangeKey('2026-12-01', '2026-12-09', now)).toBe('month')
    expect(rangeKey('2026-12-02', '2026-12-09', now)).toBe('custom')
    expect(rangeKey('', '', now)).toBe('all')
    expect(rangeKey('2026-01-01', '', now)).toBe('custom')
  })
})
