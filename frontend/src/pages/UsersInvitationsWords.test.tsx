import { screen, waitFor } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { UsersPage } from './Users'

/**
 * The people screen and its invitations show names, not keys, and are never an empty page.
 * Every workspace role the server knows has a name in both languages; an invitation row shows a role name and a date, and a
 * missing figure is a dash.
 */

const role = (key: string) => ({ role: key, id: null, custom: false, label: key })

vi.mock('@/lib/api', async (orig) => ({
  ...(await orig<typeof import('@/lib/api')>()),
  apiGet: vi.fn().mockImplementation((path: string) => {
    if (path === '/users') {
      return Promise.resolve({
        users: [
          { id: 'u1', name: 'مدير', email: 'a@example.test', role: 'admin', phone: null, is_active: true, last_seen_at: null, access_role: null },
          { id: 'u2', name: 'مندوب', email: 'b@example.test', role: 'sales', phone: null, is_active: true, last_seen_at: null, access_role: null },
        ],
        languages: ['ar', 'en'],
      })
    }
    if (path === '/invitations') {
      return Promise.resolve({ invitations: [{ id: 'i1', email: 'new@example.test', name: null, role: 'marketing_manager', expires_at: '2027-01-10T10:00:00Z', last_sent_at: null, expired: false }] })
    }
    if (path === '/roles') return Promise.resolve({ roles: ['admin', 'manager', 'sales', 'marketing_manager'].map(role) })
    return Promise.resolve({})
  }),
}))

function rawKeys(root: HTMLElement): string[] {
  const text = root.textContent ?? ''
  return Array.from(new Set(text.match(/\b[a-z][A-Za-z0-9_]*(?:\.[a-z][A-Za-z0-9_]*)+\b/g) ?? [])).filter((k) => !k.includes('@') && !/\.(test|com)$/.test(k))
}

describe('people and invitations speak in words', () => {
  it('every workspace role has a name in both languages', () => {
    const php = readFileSync(resolve(process.cwd(), '../backend/app/Enums/Role.php'), 'utf8')
    const roles = Array.from(php.matchAll(/case [A-Za-z]+ = '([a-z_]+)'/g)).map((m) => m[1]).filter((r) => r !== 'super_admin')
    expect(roles.length).toBeGreaterThan(8)

    const missing: string[] = []
    for (const lng of ['ar', 'en']) for (const r of roles) if (!i18n.exists(`roles.${r}`, { lng })) missing.push(`${lng}: roles.${r}`)
    expect(missing).toEqual([])
  })

  it('the screen with its team and a pending invitation has words and no raw key', async () => {
    useAuth.setState({ user: { id: 'u1', name: 'مدير', role: 'admin', permissions: ['users.view', 'users.edit', 'users.create', 'users.delete', 'users.execute'] } as unknown as User })
    const { container } = renderWithProviders(<UsersPage />)

    await screen.findByText('مندوب')
    await waitFor(() => expect(container.textContent).toContain('new@example.test'))
    expect((container.textContent ?? '').trim().length).toBeGreaterThan(40)
    expect(rawKeys(container)).toEqual([])
  })
})
