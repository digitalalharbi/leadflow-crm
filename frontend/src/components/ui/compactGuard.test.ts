import { readFileSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

const FILES = ['CompactRow', 'MetricStrip', 'StatusStrip', 'DetailSheet', 'SmartTable', 'DensityToggle']

describe('compact primitives guard', () => {
  for (const name of FILES) {
    const source = readFileSync(path.join(__dirname, `${name}.tsx`), 'utf8')

    it(`${name} is not built from cards and does not shrink the font`, () => {
      expect(source).not.toMatch(/from '\.\/(BoardCard|Card)'/)
      expect(source).not.toMatch(/text-\[0\.(?:[0-7]\d*)rem\]/) // nothing under 0.8rem: density never shrinks the type
      expect(source).not.toMatch(/\bh-\[\d|\bheight:\s*\d/) // no fixed height that clips content: heights are min-heights from density
    })

    it(`${name} cannot scroll the page sideways or open a native list`, () => {
      expect(source).not.toMatch(/overflow-x-(auto|scroll)/)
      expect(source).not.toMatch(/<select\b/)
    })
  }
})
