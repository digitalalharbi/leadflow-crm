import { describe, expect, it } from 'vitest'
import { channelOf, countOrDash, gaps, linkablePlatforms, segments } from './trackingOrigins'
import type { OriginPlatform } from '@/features/tracking'

const classes = { tracked: 0, campaign: 0, organic: 0, untraceable: 0, paid_missing: 0 }
const platform = (over: Partial<OriginPlatform>): OriginPlatform => ({ platform: 'meta', paid: true, leads: 10, classes, missing: 0, missing_percent: 0, no_utm: 0, action: null, lacks: [], ...over })

describe('tracking origins', () => {
  it('shows a dash, not zero, when there is nothing to measure', () => {
    expect(countOrDash(0, false)).toBeNull()
    expect(countOrDash(null, true)).toBeNull()
    expect(countOrDash(0, true)).toBe(0)
    expect(countOrDash(4, true)).toBe(4)
  })

  it('maps platforms to the link channel that carries them, and not those without one', () => {
    expect(channelOf('google_ads')).toBe('google')
    expect(channelOf('snapchat')).toBe('snapchat')
    expect(channelOf('whatsapp')).toBeNull()
  })

  it('lists only paid gaps that have an action, worst first', () => {
    const list = gaps([
      platform({ platform: 'meta', missing: 2, action: 'reconnect' }),
      platform({ platform: 'snapchat', missing: 9, action: 'create_link' }),
      platform({ platform: 'whatsapp', paid: false, missing: 5, action: 'create_link' }),
      platform({ platform: 'tiktok', missing: 0 }),
    ])
    expect(list.map((p) => p.platform)).toEqual(['snapchat', 'meta'])
  })

  it('builds origin segments summing to 100 and skips empty classes', () => {
    const s = segments({ ...classes, tracked: 1, organic: 1, paid_missing: 2 })
    expect(s.map((x) => x.key)).toEqual(['tracked', 'organic', 'paid_missing'])
    expect(s.reduce((n, x) => n + x.width, 0)).toBeCloseTo(100)
    expect(segments(classes)).toEqual([])
  })

  it('offers one-click links only for paid platforms that brought leads', () => {
    const list = linkablePlatforms([platform({ platform: 'snapchat', leads: 85 }), platform({ platform: 'meta', leads: 15 }), platform({ platform: 'whatsapp', paid: false }), platform({ platform: 'tiktok', leads: 0 })])
    expect(list.map((p) => p.platform)).toEqual(['snapchat', 'meta'])
  })
})
