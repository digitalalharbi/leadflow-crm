import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import app from '@/App.tsx?raw'

/**
 * No link, button or redirect in the app names a screen the router does not have. A path written in a
 * component (`to="/x"`, `navigate('/x')`, a menu entry) is checked against the routes in App.tsx.
 */
const SRC = resolve(process.cwd(), 'src')

function files(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const full = join(dir, name)
    if (statSync(full).isDirectory()) return name === 'test' || name === 'i18n' ? [] : files(full)
    return /\.(tsx?)$/.test(name) && !/\.test\.tsx?$/.test(name) ? [full] : []
  })
}

const patterns = Array.from((app as string).matchAll(/path="([^"]+)"/g)).map((m) => m[1])
  .concat(Array.from((app as string).matchAll(/\['(\/platform[^\]]*)\]/g)).flatMap((m) => Array.from(m[0].matchAll(/'([^']+)'/g)).map((p) => p[1])))
const matchers = patterns.filter((p) => p !== '*').map((p) => new RegExp(`^${p.replace(/:[^/]+/g, '[^/]+')}$`))

const LITERAL = /(?:\bitem\(|\bto=|\bhref=|navigate\(|\bto:\s*|\bonOpen:\s*\(\)\s*=>\s*navigate\()\s*[{]?\s*(?:"|'|`)(\/[^"'`]*)(?:"|'|`)/g

describe('links name screens that exist', () => {
  it('reads the router', () => {
    expect(matchers.length).toBeGreaterThan(40)
  })

  it('has no dead internal link', () => {
    const dead: string[] = []

    for (const file of files(SRC)) {
      const source = readFileSync(file, 'utf8')

      for (const m of source.matchAll(LITERAL)) {
        const raw = m[1]
        if (raw.startsWith('//') || raw.startsWith('/api/') || /\.(png|svg|jpg|webp|ico|json|js|css|xml|txt|pdf|ics)$/.test(raw) || raw.startsWith('/storage') || raw.startsWith('/.well-known')) continue

        if (/^\/\$\{[^}]*\}$/.test(raw)) continue // a wholly dynamic address (the marketing menu): nothing to read

        const path = raw.split(/[?#]/)[0].replace(/\$\{[^}]*\}/g, 'x').replace(/\/+$/, '') || '/'

        if (!matchers.some((r) => r.test(path))) dead.push(`${file.replace(SRC, 'src')}: ${raw}`)
      }
    }

    expect([...new Set(dead)]).toEqual([])
  })
})
