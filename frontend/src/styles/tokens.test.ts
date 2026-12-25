import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

const code = import.meta.glob('../**/*.{ts,tsx}', { query: '?raw', import: 'default', eager: true }) as Record<string, string>
// Vitest hands back stylesheets empty, so these are read from disk.
const sheets = Object.fromEntries(Object.keys(import.meta.glob('../**/*.css')).map((path) => [path, readFileSync(new URL(path, import.meta.url), 'utf8')]))
const sources: Record<string, string> = { ...code, ...sheets }

/**
 * A colour asked for by a name nobody defined is not an error anywhere: the browser drops the rule and the text keeps the
 * colour around it. `--brand-ink` was missing like that, and every selected chip read dark on dark.
 */
describe('brand tokens', () => {
  it('defines every --brand-* the product uses', () => {
    const files = Object.entries(sources).filter(([path]) => !path.includes('.test.'))
    const defined = new Set<string>()
    const used = new Map<string, string>()

    for (const [path, text] of files) {
      for (const m of text.matchAll(/(--brand[a-z-]*)['"]?\s*:/g)) defined.add(m[1])
      // With a fallback (`var(--x, …)`) the name may be absent on purpose.
      for (const m of text.matchAll(/var\((--brand[a-z-]*)\)/g)) if (!used.has(m[1])) used.set(m[1], path)
    }

    expect(used.size).toBeGreaterThan(4)
    expect([...used].filter(([name]) => !defined.has(name))).toEqual([])
  })
})
