import { describe, expect, it } from 'vitest'
import { funnelStages, leadRate, linkState, needsAction, unknownShare } from './linkCentre'

const stats = (clicks: number, leads: number) => ({ clicks, leads }) as never
const link = (is_active: boolean, is_live: boolean, clicks: number, leads: number) => ({ is_active, is_live, stats: stats(clicks, leads) })

describe('linkState', () => {
  it('says paused, expired, quiet, leaky, earning and running from the counts alone', () => {
    expect(linkState(link(false, false, 50, 0))).toBe('paused')
    expect(linkState(link(true, false, 50, 0))).toBe('expired')
    expect(linkState(link(true, true, 0, 0))).toBe('quiet')
    expect(linkState(link(true, true, 25, 0))).toBe('leaky')
    expect(linkState(link(true, true, 25, 2))).toBe('earning')
    expect(linkState(link(true, true, 5, 0))).toBe('running')
  })
  it('asks for action on expired, quiet and leaky only', () => {
    expect(['paused', 'expired', 'quiet', 'leaky', 'earning', 'running'].filter((s) => needsAction(s as never))).toEqual(['expired', 'quiet', 'leaky'])
  })
})

describe('leadRate', () => {
  it('is absent, not zero, when nobody tapped', () => {
    expect(leadRate(0, 0)).toBeNull()
    expect(leadRate(null, 3)).toBeNull()
    expect(leadRate(200, 10)).toBe(5)
  })
})

describe('funnelStages', () => {
  const rows = ['click', 'view', 'form_start', 'submit', 'qualified', 'won'].map((key, i) => ({ key, count: i === 0 ? 10 : 0, drop_off: null, of_start: null }))
  it('leaves out the page steps when no link opens a page', () => {
    expect(funnelStages(rows).map((r) => r.key)).toEqual(['click', 'qualified', 'won'])
  })
  it('keeps them when a page was viewed', () => {
    const withPage = rows.map((r) => (r.key === 'view' ? { ...r, count: 4 } : r))
    expect(funnelStages(withPage)).toHaveLength(6)
  })
})

describe('unknownShare', () => {
  it('is the unclaimed share of all leads, absent with none', () => {
    expect(unknownShare({ leads: 1, claimed: 3, previous: 0 })).toBe(25)
    expect(unknownShare({ leads: 0, claimed: 0, previous: 0 })).toBeNull()
  })
})
