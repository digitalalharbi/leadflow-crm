import { describe, expect, it } from 'vitest'
import { budgetFor, judge, ratchet, REBUILT_BUDGET, type CompactMetrics } from './compactRatchet'

const m = (over: Partial<CompactMetrics> = {}): CompactMetrics => ({ screens: 2.8, bigBlocks: 13, nestedCards: 9, scrollAreas: 1, wastedPct: 30, unreachable: 0, clipped: 0, outside: 0, loadMs: 1500, ...over })

describe('compact ratchet', () => {
  it('measures a page seen for the first time and does not fail it', () => {
    expect(judge('/a@1440', m(), {}, false).failures).toEqual([])
  })
  it('fails a page that got worse than its allowance, and not one inside the slack', () => {
    const base = { '/a@1440': m() }
    expect(judge('/a@1440', m({ bigBlocks: 14 }), base, false).failures).toEqual(['bigBlocks went from 13 to 14'])
    expect(judge('/a@1440', m({ screens: 2.83, loadMs: 3000 }), base, false).failures).toEqual([])
  })
  it('reports what improved', () => {
    expect(judge('/a@1440', m({ bigBlocks: 5 }), { '/a@1440': m() }, false).improved).toEqual(['bigBlocks'])
  })
  it('holds a rebuilt page to the budget with no allowance', () => {
    const v = judge('/a@1440', m({ screens: REBUILT_BUDGET.screens, bigBlocks: 4, nestedCards: 0 }), { '/a@1440': m() }, true)
    expect(v.failures).toEqual([])
    expect(judge('/a@1440', m(), {}, true).failures.length).toBe(3)
  })
  it('lets a rebuilt page be longer on a phone and nowhere else', () => {
    expect(budgetFor(390).screens).toBe(4)
    expect(budgetFor(1440).screens).toBe(REBUILT_BUDGET.screens)
    expect(judge('/a@390', m({ screens: 3.5, bigBlocks: 2, nestedCards: 0 }), {}, true, 390).failures).toEqual([])
  })
  it('only ever lowers the allowance', () => {
    const next = ratchet({ '/a@1440': m() }, { '/a@1440': m({ bigBlocks: 20, screens: 1.5 }), '/b@390': m() })
    expect(next['/a@1440']?.bigBlocks).toBe(13)
    expect(next['/a@1440']?.screens).toBe(1.5)
    expect(next['/b@390']?.bigBlocks).toBe(13)
  })
})
