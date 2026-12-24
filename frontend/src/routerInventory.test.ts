import { describe, expect, it } from 'vitest'
import { NOT_SWEPT, PARAM_ROUTES, PLATFORM_PATTERNS, PLATFORM_ROUTES, PLATFORM_SECTIONS, PUBLIC_ROUTES, WORKSPACE_ROUTES } from '../e2e/fixtures/routes'
import app from './App.tsx?raw'
import platform from './pages/Platform.tsx?raw'

/**
 * The design sweep (`e2e/specs/design-sweep.spec.ts`) opens every route of the router. This reads the router itself, so a
 * page added without being listed for the sweep (or deliberately excluded with a reason) fails here, in unit tests.
 */
describe('router inventory', () => {
  // Routes written one by one, and routes generated from a list: `['/a', '/b'].map((path) => (<Route path={path} …`.
  const direct = Array.from((app as string).matchAll(/<Route\s+path="([^"]+)"/g)).map((m) => m[1])
  const generated = Array.from((app as string).matchAll(/\[((?:'[^']+',?\s*)+)\]\.map\(\((\w+)\) => \(\s*<Route[^>]*path=\{\2\}/g)).flatMap((m) => Array.from(m[1].matchAll(/'([^']+)'/g)).map((p) => p[1]))
  const declared = Array.from(new Set([...direct, ...generated]))
  const known = new Set([...PUBLIC_ROUTES, ...WORKSPACE_ROUTES, ...PARAM_ROUTES.map((r) => r.pattern), ...PLATFORM_PATTERNS, ...NOT_SWEPT])

  it('lists every declared route for the sweep or excludes it by name', () => {
    expect(declared.length).toBeGreaterThan(40)
    expect(declared.filter((path) => !known.has(path))).toEqual([])
  })

  it('sees the routes registered through a mapped array of paths', () => {
    expect(declared).toContain('/platform/:section')
    expect(declared).toContain('/platform/companies/:id')
  })

  it('names no route the router does not declare', () => {
    const swept = [...PUBLIC_ROUTES, ...WORKSPACE_ROUTES, ...PARAM_ROUTES.map((r) => r.pattern), ...PLATFORM_PATTERNS]
    expect(swept.filter((path) => !declared.includes(path))).toEqual([])
  })

  it('sees the routes the router generates from a list (the owner console)', () => {
    expect(declared).toEqual(expect.arrayContaining(['/platform', '/platform/:section', '/platform/companies/:id']))
  })

  it('sweeps one address per console section, the same sections the page has', () => {
    const sections = Array.from(((platform as string).match(/const SECTIONS = \[([^\]]+)\]/) ?? [])[1].matchAll(/'([^']+)'/g)).map((m) => m[1])
    expect(PLATFORM_SECTIONS).toEqual(sections)
    expect(PLATFORM_ROUTES).toHaveLength(sections.length + 1)
  })
})
