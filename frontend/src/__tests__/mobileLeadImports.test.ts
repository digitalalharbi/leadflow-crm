import fs from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

// A phone works a lead without downloading the laptop's charts. Walk the static imports of the mobile lead
// screen; any path that reaches components/charts fails with the chain that pulled it in.
const root = path.resolve(__dirname, '..')

function resolve(from: string, spec: string): string | undefined {
  const base = spec.startsWith('@/') ? path.join(root, spec.slice(2)) : path.resolve(path.dirname(from), spec)
  return [`${base}.tsx`, `${base}.ts`, path.join(base, 'index.ts'), path.join(base, 'index.tsx')].find((c) => fs.existsSync(c))
}

function chartChains(entry: string): string[] {
  const seen = new Set<string>()
  const hits: string[] = []
  const walk = (file: string, chain: string[]) => {
    if (seen.has(file)) return
    seen.add(file)
    if (/components[\\/]charts[\\/]/.test(file)) { hits.push([...chain, file].map((f) => path.relative(root, f)).join(' > ')); return }
    const source = fs.readFileSync(file, 'utf8')
    for (const m of source.matchAll(/^(?:import|export)\s(?!type\s)[^'"]*?from\s+'([^']+)'/gm)) {
      if (!m[1].startsWith('@/') && !m[1].startsWith('.')) continue
      const next = resolve(file, m[1])
      if (next) walk(next, [...chain, file])
    }
  }
  walk(entry, [])
  return hits
}

describe('mobile lead screen', () => {
  it('never statically imports the charts', () => {
    expect(chartChains(path.join(root, 'components/mobile/MobileLeadScreen.tsx'))).toEqual([])
  })
})
