import { describe, expect, it } from 'vitest'
import { leadsHref } from './linkLists'
import { overallRate } from './linkCentre'
import type { TrackingLink } from '@/features/tracking'

const range = { from: '2026-12-01', to: '2026-12-30' }
const link = (id: string, clicks: number, leads: number, live = true) => ({ id, is_active: live, is_live: live, stats: { clicks, leads } }) as unknown as TrackingLink

describe('leadsHref', () => {
  it('names the link, the period and the funnel step', () => {
    expect(leadsHref({ linkId: 'L1', range }, 'won')).toBe('/leads?date_from=2026-12-01&date_to=2026-12-30&tracking_link=L1&funnel=won')
    expect(leadsHref({ linkId: 'L1', range }, 'leads')).toBe('/leads?date_from=2026-12-01&date_to=2026-12-30&tracking_link=L1')
    expect(leadsHref({ unclaimed: true, range }, 'leads')).toContain('touched=0')
    expect(leadsHref({ channel: 'meta', range }, 'qualified')).toContain('touch_channel=meta')
  })

  it('has no list for a tap, a view, a form start or a submission', () => {
    for (const k of ['click', 'view', 'form_start', 'submit', 'whatsapp']) expect(leadsHref({ range }, k)).toBeNull()
  })
})

describe('the overall rate', () => {
  it('is from sums, and absent without taps', () => {
    expect(overallRate([link('a', 100, 10), link('b', 300, 10)])).toBe(5)
    expect(overallRate([link('a', 0, 0)])).toBeNull()
  })
})
