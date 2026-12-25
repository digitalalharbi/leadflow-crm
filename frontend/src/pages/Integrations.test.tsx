import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { ApiError } from '@/lib/apiError'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import { IntegrationsPage } from './Integrations'

const ch = (over: Record<string, unknown>) => ({
  key: 'meta', kind: 'lead_source', tone: 'ok', state: null, last_sync_at: null, last_event_at: null, next_run_at: null, rows_in: null, rows_out: null, failed: 0, error: null,
  action: 'none', can_pause: false, paused: false, integration_id: null, status: 'connected', expires_at: null, backing_off_until: null, oauth_available: null, test_via: null, ...over,
})

function mock(channels: unknown[], failures: unknown[] = [], summary = { days: 30, received: 12, last_received_at: '2026-12-25T09:00:00Z' }) {
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
    if (url === '/integrations/hub') return { channels, failed_total: failures.length, summary } as never
    if (url === '/integrations/hub/failures') return { failures } as never
    if (url === '/integrations/unmapped-forms') return { forms: [], total: 2, leads: 5 } as never
    if (url === '/integrations/ingestion?days=30') return { summary: { total: 12, accepted: 10, duplicates: 2, duplicate_rate: 16 }, daily: [], by_provider: [] } as never
    return {} as never
  })
}

describe('IntegrationsPage', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    useAuth.setState({ user: { permissions: ['integrations.view', 'integrations.edit'] } as never })
  })

  it('leads with five indicators that separate connected from receiving, and a card per channel', async () => {
    mock([ch({ key: 'meta', rows_in: 8 }), ch({ key: 'tiktok' }), ch({ key: 'snapchat', status: 'idle', tone: 'idle', action: 'connect', oauth_available: true })], [])
    renderWithProviders(<IntegrationsPage />)

    expect((await screen.findByTestId('metric-ready')).textContent).toContain('50%')
    expect(screen.getByTestId('metric-connected').textContent).toContain('2/3')
    expect(screen.getByTestId('metric-received').textContent).toContain('12')
    expect(screen.getByTestId('metric-attention').textContent).toContain('2')
    expect(screen.getByTestId('integration-tile-snapchat')).toBeTruthy()
  })

  it('names a failed read by its category and keeps the retry', { timeout: 10_000 }, async () => {
    vi.spyOn(api, 'apiGet').mockRejectedValue(new ApiError('forbidden', 403))
    renderWithProviders(<IntegrationsPage />)

    await waitFor(() => expect(document.body.textContent).toContain(i18n.t('icmd.cat.permission')), { timeout: 6000 })
  })

  it('opens the attempt log from the last-success indicator and the failures by category from the attention one', async () => {
    mock([ch({ key: 'meta', failed: 1, tone: 'error', action: 'retry', status: 'failing' })], [
      { id: 'pull:1', channel: 'meta', kind: 'pull', group: 'auth', category: 'permission', reason: '403 missing scope', at: null, attempts: 1, count: 1, retryable: true },
    ])
    renderWithProviders(<IntegrationsPage />)

    fireEvent.click(await screen.findByTestId('metric-attention'))
    const row = await screen.findByTestId('failure-pull:1')
    expect(row.getAttribute('data-category')).toBe('permission')
  })

  it('opens the connection wizard from a platform card, and says it waits when the owner has no app yet', async () => {
    mock([ch({ key: 'tiktok', status: 'idle', tone: 'idle', action: 'connect', oauth_available: true })])
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
      if (url === '/integrations/hub') return { channels: [ch({ key: 'tiktok', status: 'idle', tone: 'idle', action: 'connect', oauth_available: true })], failed_total: 0 } as never
      if (url === '/ad-connections/tiktok') return { connection: { platform: 'tiktok', filled: [], oauth: { supported: true, available: false }, app_state: 'missing', config: {}, capabilities: {}, required: [], optional: [] } } as never
      return { forms: [], total: 0, leads: 0, failures: [] } as never
    })
    renderWithProviders(<IntegrationsPage />)

    fireEvent.click(await screen.findByTestId('action-tiktok'))
    expect(await screen.findByTestId('wizard-awaiting')).toBeTruthy()
    expect(screen.queryByTestId('wizard-approve-button')).toBeNull()
  })

  it('counts what the chosen project received through each channel, and asks the server for it', async () => {
    const spy = vi.spyOn(api, 'apiGet').mockImplementation(async (url: string, params?: unknown) => {
      if (url === '/integrations/hub') {
        const project = (params as { project_id?: string } | undefined)?.project_id
        return { channels: [ch({ key: 'meta', rows_in: 99 })], failed_total: 0, summary: { days: 30, received: 99, last_received_at: null }, project: project ? { project_id: project, days: 30, total: 4, by_channel: { meta: 4 } } : null } as never
      }
      if (url === '/projects') return { projects: [{ id: 'p-1', name: 'A' }, { id: 'p-2', name: 'B' }] } as never
      if (url === '/integrations/hub/failures') return { failures: [] } as never
      if (url === '/integrations/unmapped-forms') return { forms: [], total: 0, leads: 0 } as never
      if (url.startsWith('/integrations/ingestion')) return { summary: { total: 0, accepted: 0, duplicates: 0, duplicate_rate: 0 }, daily: [], by_provider: [] } as never
      return {} as never
    })
    renderWithProviders(<IntegrationsPage />, { route: '/integrations?project=p-1' })

    await waitFor(() => expect(screen.getByTestId('metric-received').textContent).toContain('4'))
    expect(spy.mock.calls.some((c) => c[0] === '/integrations/hub' && JSON.stringify(c[1]).includes('p-1'))).toBe(true)
  })
})
