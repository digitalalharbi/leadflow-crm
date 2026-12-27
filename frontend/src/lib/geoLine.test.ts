import { describe, expect, it } from 'vitest'
import { geoLine } from './geoLine'

const t = (k: string) => k.split('.').pop() as string

describe('geoLine', () => {
  it('says where, who said it and how precisely', () => {
    expect(geoLine({ country: 'SA', region: 'الرياض', geo_source: 'stated_form', geo_precision: 'region' }, t)).toBe('SA · الرياض (stated_form، region)')
  })
  it('is a dash-ready null when nothing was said, never a zero', () => {
    expect(geoLine({ country: null, region: null }, t)).toBeNull()
    expect(geoLine({}, t)).toBeNull()
  })
  it('keeps the place alone when the source is unknown', () => {
    expect(geoLine({ country: 'KW' }, t)).toBe('KW')
  })
})
