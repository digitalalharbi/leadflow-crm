import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { AdConnectionsPanel } from './AdConnectionsPanel'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

describe('AdConnectionsPanel', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
  })

  it('ends a failed read in a retry, never in a placeholder that waits forever', async () => {
    vi.spyOn(api, 'apiGet').mockRejectedValue(new Error('boom'))
    renderWithProviders(<AdConnectionsPanel />)

    expect((await screen.findAllByRole('button', { name: /إعادة|حاول|retry/i })).length).toBeGreaterThan(0)
    await vi.waitFor(() => expect(document.querySelectorAll('.skeleton')).toHaveLength(0))
  })

  it('shows one reconnect action with the last renewal in its tooltip, and the state in one colour', async () => {
    const connection = (platform: string) => ({
      platform, built: true, state: 'ready', mode: 'live', required: [], optional: [], filled: ['access_token'], config: { via: 'oauth' }, capabilities: {},
      last_test_ok_at: null, last_sync_ok_at: null, last_error: null, stand_in: false, oauth: { supported: true, available: true },
      reconnect: platform === 'snapchat' ? { needed: true, reason: 'refused', expires_at: null, renewed_at: '2026-12-20T10:00:00Z' } : { needed: false, reason: null, expires_at: null, renewed_at: null },
    })
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url.startsWith('/ad-connections/')) return Promise.resolve({ connection: connection(url.split('/')[2]) }) as never
      if (url === '/integrations/health') return Promise.resolve({ integrations: [] }) as never
      if (url === '/conversions/capabilities') return Promise.resolve({ matrix: [] }) as never
      if (url === '/conversions/ledger') return Promise.resolve({ items: [], totals: {}, meta: { page: 1, last_page: 1, total: 0 } }) as never
      return Promise.resolve({}) as never
    })
    renderWithProviders(<AdConnectionsPanel />)

    const reconnect = await screen.findByTestId('reconnect-snapchat')
    expect(reconnect.getAttribute('title')).toMatch(/\S/)
    expect(screen.getAllByTestId(/^reconnect-/)).toHaveLength(1)
    expect(screen.getByTestId('state-snapchat')).toHaveAttribute('data-needs-reconnect', 'yes')
    expect(screen.getByTestId('state-tiktok')).toHaveAttribute('data-needs-reconnect', 'no')
    expect(screen.getByTestId('lead-flow-x')).toHaveAttribute('data-tone', 'off')
  })

  const withConnections = (over: (platform: string) => Record<string, unknown>) => {
    const connection = (platform: string) => ({
      platform, built: true, state: 'ready', mode: 'live', required: [], optional: [], filled: [], config: {}, capabilities: {},
      last_test_ok_at: null, last_sync_ok_at: null, last_error: null, stand_in: false, oauth: { supported: true, available: true },
      reconnect: { needed: false, reason: null, expires_at: null, renewed_at: null }, app_state: 'ready', legacy_manual: false,
      ...over(platform),
    })
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url.startsWith('/ad-connections/')) return Promise.resolve({ connection: connection(url.split('/')[2]) }) as never
      if (url === '/integrations/health') return Promise.resolve({ integrations: [] }) as never
      if (url === '/conversions/capabilities') return Promise.resolve({ matrix: [] }) as never
      if (url === '/conversions/ledger') return Promise.resolve({ items: [], totals: {}, meta: { page: 1, last_page: 1, total: 0 } }) as never
      return Promise.resolve({}) as never
    })
  }

  it('says a provider awaits platform keys instead of showing a key form', async () => {
    withConnections((p) => (p === 'tiktok' ? { app_state: 'missing', oauth: { supported: true, available: false } } : {}))
    renderWithProviders(<AdConnectionsPanel />)

    expect(await screen.findByTestId('awaiting-keys-tiktok')).toBeInTheDocument()
    expect(document.querySelectorAll('input[type="password"]')).toHaveLength(0)
  })

  it('offers a hand-typed connection an official reconnect-with-approval card', async () => {
    withConnections((p) => (p === 'tiktok' ? { legacy_manual: true, filled: ['access_token'] } : {}))
    renderWithProviders(<AdConnectionsPanel />)

    expect(await screen.findByTestId('legacy-tiktok')).toBeInTheDocument()
    expect(screen.queryByTestId('legacy-snapchat')).toBeNull()
  })

  it('says a move to approval is being checked, and that the old connection still works when it fails', async () => {
    withConnections((p) => (p === 'tiktok' ? { legacy_manual: true, migration: { state: 'failed', note: 'accounts_lost', at: null } } : {}))
    renderWithProviders(<AdConnectionsPanel />)

    const line = await screen.findByTestId('migration-tiktok')
    expect(line.getAttribute('title')).toMatch(/\S/)
    expect(screen.queryByTestId('migration-snapchat')).toBeNull()
  })
})
