import { describe, expect, it } from 'vitest'
import { NOT_SWEPT, PARAM_ROUTES, PUBLIC_ROUTES, WORKSPACE_ROUTES } from '../e2e/fixtures/routes'
import app from './App.tsx?raw'

/**
 * The design sweep (`e2e/specs/design-sweep.spec.ts`) opens every route of the router. This reads the router itself, so a
 * page added without being listed for the sweep (or deliberately excluded with a reason) fails here, in unit tests.
 */
describe('router inventory', () => {
  const declared = Array.from(new Set(Array.from((app as string).matchAll(/<Route\s+path="([^"]+)"/g)).map((m) => m[1])))
  const known = new Set([...PUBLIC_ROUTES, ...WORKSPACE_ROUTES, ...PARAM_ROUTES.map((r) => r.pattern), ...NOT_SWEPT])

  it('lists every declared route for the sweep or excludes it by name', () => {
    expect(declared.length).toBeGreaterThan(40)
    expect(declared.filter((path) => !known.has(path))).toEqual([])
  })

  it('names no route the router does not declare', () => {
    const swept = [...PUBLIC_ROUTES, ...WORKSPACE_ROUTES, ...PARAM_ROUTES.map((r) => r.pattern)]
    expect(swept.filter((path) => !declared.includes(path))).toEqual([])
  })
})
