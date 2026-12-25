import { existsSync, readFileSync, statSync } from 'node:fs'
import { dirname, normalize, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/*
 * What every visitor downloads before anything else is whatever App.tsx imports without `lazy`.
 * One import from an index file is enough to pull every chart into it, and then a rep's phone
 * downloads them to open one lead. This walks the static imports and names the path that did it.
 */
const SRC = resolve(process.cwd(), 'src')

function locate(specifier: string, from: string): string | null {
  const base = specifier.startsWith('@/')
    ? resolve(SRC, specifier.slice(2))
    : specifier.startsWith('.') ? normalize(resolve(dirname(from), specifier)) : null
  if (!base) return null
  return ['', '.tsx', '.ts', '/index.ts', '/index.tsx'].map((end) => base + end).find((file) => existsSync(file) && statSync(file).isFile()) ?? null
}

function staticImports(file: string): string[] {
  const statement = /^\s*(?:import|export)\s+(?!type\b)(?:[^'";]*?\sfrom\s+)?['"]([^'"]+)['"]/gm
  return [...readFileSync(file, 'utf8').matchAll(statement)].map((match) => locate(match[1], file)).filter((found): found is string => found !== null)
}

describe('the first bundle', () => {
  it('holds no charts, so a phone does not download them to open a lead', () => {
    const start = resolve(SRC, 'App.tsx')
    const cameFrom = new Map<string, string | null>([[start, null]])
    const queue = [start]
    let chart: string | null = null

    while (queue.length > 0 && !chart) {
      const file = queue.shift()!
      if (file.includes('/components/charts/')) { chart = file; break }
      for (const next of staticImports(file)) {
        if (!cameFrom.has(next)) { cameFrom.set(next, file); queue.push(next) }
      }
    }

    const path: string[] = []
    for (let at = chart; at; at = cameFrom.get(at) ?? null) path.unshift(at.replace(`${SRC}/`, ''))

    expect(cameFrom.size, 'the walk found nothing, so it proves nothing').toBeGreaterThan(50)
    expect(path.join(' -> ')).toBe('')
  })
})
