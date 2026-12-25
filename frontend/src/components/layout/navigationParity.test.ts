import { describe, expect, it } from 'vitest'
import app from '@/App.tsx?raw'
import nav from './navigation.ts?raw'

/**
 * A menu never offers a page the route will turn away. For every destination in `navigation.ts` that names a
 * permission, that permission must be one the route itself accepts (`RequirePermission any=[…]`): the menu may be
 * stricter than the route, never looser — a looser menu is the "open a page, bounce home in silence" the owner rejected.
 */
describe('navigation parity', () => {
  const routes = new Map<string, string[]>()
  for (const m of (app as string).matchAll(/<Route path="([^"]+)" element=\{<RequirePermission any=\{\[([^\]]*)\]\}/g)) {
    routes.set(m[1], Array.from(m[2].matchAll(/'([^']+)'/g)).map((p) => p[1]))
  }
  const items = Array.from((nav as string).matchAll(/item\('([^']+)',\s*'[^']+',\s*\w+,\s*'([^']+)'/g)).map((m) => ({ to: m[1], permission: m[2] }))

  it('reads the router and the menu', () => {
    expect(routes.size).toBeGreaterThan(20)
    expect(items.length).toBeGreaterThan(15)
  })

  it('names each destination once: a second entry is a repeated link and a duplicate key on every page', () => {
    const addresses = items.map((i) => i.to)
    expect(addresses.filter((to, i) => addresses.indexOf(to) !== i)).toEqual([])
  })

  it('offers no destination whose permission the route does not accept', () => {
    // Stricter on purpose: everybody who works leads may also read them, but finance reads leads and has no follow-ups to work.
    const stricter: Record<string, string> = { '/follow-ups': 'leads.execute' }
    const looser = items.filter((i) => routes.has(i.to) && !routes.get(i.to)!.includes(i.permission) && stricter[i.to] !== i.permission).map((i) => `${i.to} needs ${i.permission}, route accepts ${routes.get(i.to)!.join('|')}`)
    expect(looser).toEqual([])
  })
})
