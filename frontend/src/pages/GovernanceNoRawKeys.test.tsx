import { fireEvent, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { AccessPage } from './Access'
import { AuditPage } from './Audit'
import type { AccessState } from '@/features/access'

/**
 * The governance screens (access matrix, roles, audit) never show a raw translation key and are never an empty page.
 * A missing key renders as its own path (`access.tabInterface`), which is what a person would read on a phone.
 * Layout at 320 and 390 is the browser suite's job; this watches the words.
 */

const state: AccessState = {
  roles: [
    { key: 'agent', id: 'r1', name: 'مندوب', description: null, system: false, base_role: 'sales', scoped: false, external: false, enforced: true, locked: false, base_grants: {}, grants: { leads: ['view'] }, elements: [], users_count: 2 },
    { key: 'sales', id: null, name: 'المبيعات', description: null, system: true, base_role: 'sales', scoped: false, external: false, enforced: true, locked: true, base_grants: { leads: ['view'] }, grants: { leads: ['view'] }, elements: [], users_count: 5 },
  ],
  resources: ['leads', 'revenue'],
  actions: ['view', 'edit'],
  view_only: [],
  kinds: ['page'],
  elements: [{ key: 'page.leads', kind: 'page', needs: ['leads.view'] }, { key: 'page.dashboard', kind: 'page', needs: ['dashboard.view'] }],
  workspace: [],
  projects: [],
  users: [],
}

vi.mock('@/features/access', async (orig) => ({
  ...(await orig<typeof import('@/features/access')>()),
  fetchAccess: () => Promise.resolve(state),
}))
vi.mock('@/features/leads', async (orig) => ({
  ...(await orig<typeof import('@/features/leads')>()),
  fetchAssignableUsers: () => Promise.resolve([]),
}))
vi.mock('@/lib/api', async (orig) => ({
  ...(await orig<typeof import('@/lib/api')>()),
  apiGet: vi.fn().mockResolvedValue({
    entries: [{ id: '1', at: '2026-12-20T10:00:00Z', category: 'status', action: 'lead.status_changed', actor: 'منى', actor_id: 'p1', subject: null, before: null, after: null, source: 'user', lead_id: null }],
    categories: [],
    summary: { total: 1, categories: { status: 1 }, sources: { user: 1 }, actors: [{ id: 'p1', name: 'منى', count: 1 }], buckets: [{ key: '2026-12-20', count: 1 }], monthly: false },
  }),
}))

/** A translation key looks like `area.camelOrSnake` and nothing else on these screens does (no dots in Arabic words, emails or numbers). */
function rawKeys(root: HTMLElement): string[] {
  const text = root.innerText ?? root.textContent ?? ''
  return Array.from(new Set(text.match(/\b[a-z][A-Za-z0-9_]*(?:\.[a-z][A-Za-z0-9_]*)+\b/g) ?? [])).filter((k) => !k.includes('@'))
}

describe('governance screens carry words, not keys', () => {
  it('the access screen, on every tab', async () => {
    const { container } = renderWithProviders(<AccessPage />)
    await screen.findByTestId('access-tabs')

    for (const tab of ['roles', 'interface', 'overrides', 'preview']) {
      const button = await screen.findByTestId(`tab-${tab}`)
      fireEvent.click(button)
      await screen.findByTestId('access-tabs')
      expect((container.textContent ?? '').trim().length, `${tab} is empty`).toBeGreaterThan(20)
      expect(rawKeys(container), `${tab} shows a raw key`).toEqual([])
    }
  })

  it('the audit screen', async () => {
    const { container } = renderWithProviders(<AuditPage />)
    await screen.findByTestId('audit-list')

    expect((container.textContent ?? '').trim().length).toBeGreaterThan(20)
    expect(rawKeys(container)).toEqual([])
  })
})

describe('every screen part the server can hide has a name in both languages', () => {
  const php = readFileSync(resolve(process.cwd(), '../backend/config/features.php'), 'utf8')
  const parts = Array.from(php.matchAll(/^\s*'([a-z_]+\.[a-z_.]+)' => \['kind' => '([a-z_]+)'/gm)).map((m) => ({ key: m[1], kind: m[2] }))

  it('reads the server list', () => {
    expect(parts.length).toBeGreaterThan(30)
  })

  it('each part and each kind is translated, so the interface tab never shows a path', () => {
    const missing: string[] = []
    for (const lng of ['ar', 'en']) {
      for (const { key, kind } of parts) {
        if (!i18n.exists(`access.element.${key}`, { lng })) missing.push(`${lng}: access.element.${key}`)
        if (!i18n.exists(`access.kind.${kind}`, { lng })) missing.push(`${lng}: access.kind.${kind}`)
      }
    }
    expect(Array.from(new Set(missing))).toEqual([])
  })
})
