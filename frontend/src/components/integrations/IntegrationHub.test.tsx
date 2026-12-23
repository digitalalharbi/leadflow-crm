import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { IntegrationHub } from './IntegrationHub'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const channel = (over: Record<string, unknown>) => ({
  key: 'meta', kind: 'lead_source', tone: 'ok', state: 'live_verified', last_sync_at: null, last_event_at: null, next_run_at: null,
  rows_in: null, rows_out: null, failed: 0, error: null, action: 'none', can_pause: false, paused: false, integration_id: null,
  status: 'connected', expires_at: null, backing_off_until: null, oauth_available: null, test_via: null, ...over,
})

const failure = (over: Record<string, unknown>) => ({
  id: 'pull:11111111-1111-1111-1111-111111111111', channel: 'meta', kind: 'pull', group: 'auth', reason: 'Token expired',
  at: null, attempts: 2, count: 3, retryable: true, ...over,
})

function mockApi(channels: unknown[], failures: unknown[]) {
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
    if (url === '/integrations/hub') return { channels, failed_total: failures.length } as never
    if (url === '/integrations/hub/failures') return { failures } as never
    return { integrations: [] } as never
  })
}

describe('IntegrationHub', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
  })

  it('shows one card per channel with a dash where nothing was ever counted', async () => {
    mockApi([channel({ key: 'meta' }), channel({ key: 'tiktok', tone: 'idle', state: 'not_configured', action: 'connect' })], [])
    renderWithProviders(<IntegrationHub onConfigure={vi.fn()} />)

    expect(await screen.findByTestId('integration-tile-meta')).toBeTruthy()
    expect(screen.getByTestId('integration-tile-tiktok').textContent).toContain('—')
    expect(screen.getByTestId('integration-tile-tiktok').textContent).not.toMatch(/\b0\b/)
  })

  it('sends connect to the channel’s own settings', async () => {
    const onConfigure = vi.fn()
    mockApi([channel({ key: 'tiktok', tone: 'idle', state: 'not_configured', action: 'connect' })], [])
    renderWithProviders(<IntegrationHub onConfigure={onConfigure} />)

    fireEvent.click(await screen.findByTestId('action-tiktok'))
    expect(onConfigure).toHaveBeenCalledWith('tiktok')
  })

  it('retries a channel’s failures through the server path, in one request', async () => {
    mockApi([channel({ tone: 'error', failed: 1, action: 'retry', integration_id: 'x' })], [failure({})])
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ results: [{ id: 'pull:11111111-1111-1111-1111-111111111111', ok: true, result: 'done' }] } as never)
    renderWithProviders(<IntegrationHub onConfigure={vi.fn()} />)

    await waitFor(() => expect(screen.getByTestId('failed-meta').textContent).toContain('1'))
    fireEvent.click(await screen.findByTestId('action-meta'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/integrations/hub/retry', { ids: ['pull:11111111-1111-1111-1111-111111111111'] }))
  })

  it('opens the failures drawer, filters by reason, and offers no retry for what cannot be retried here', async () => {
    mockApi(
      [channel({ tone: 'error', failed: 2, action: 'retry' })],
      [failure({}), failure({ id: 'log:22222222-2222-2222-2222-222222222222', kind: 'inbound', group: 'data', retryable: false, reason: 'Invalid phone' })],
    )
    renderWithProviders(<IntegrationHub onConfigure={vi.fn()} />)

    fireEvent.click(await screen.findByTestId('open-failures'))
    expect(await screen.findByTestId('failure-log:22222222-2222-2222-2222-222222222222')).toBeTruthy()
    expect(screen.queryByTestId('retry-log:22222222-2222-2222-2222-222222222222')).toBeNull()
    expect(screen.getByTestId('retry-pull:11111111-1111-1111-1111-111111111111')).toBeTruthy()

    fireEvent.click(screen.getByTestId('failures-group-data'))
    expect(screen.queryByTestId('failure-pull:11111111-1111-1111-1111-111111111111')).toBeNull()
  })

  it('ends a failed read in a retry, never a placeholder', { timeout: 15_000 }, async () => {
    vi.spyOn(api, 'apiGet').mockRejectedValue(new Error('boom'))
    renderWithProviders(<IntegrationHub onConfigure={vi.fn()} />)

    expect((await screen.findAllByRole('button', { name: /إعادة|حاول|retry/i }, { timeout: 6000 })).length).toBeGreaterThan(0)
  })

  it('names the truth of each connection in one chip and the one thing to press', async () => {
    const soon = new Date(Date.now() + 3 * 86_400_000).toISOString()
    mockApi([
      channel({ key: 'tiktok', tone: 'idle', status: 'awaiting_credentials', action: 'connect', oauth_available: false }),
      channel({ key: 'meta', tone: 'warn', status: 'expiring', action: 'reconnect', expires_at: soon }),
      channel({ key: 'snapchat', status: 'connected', action: 'test', test_via: 'ads' }),
      channel({ key: 'google_ads', tone: 'error', status: 'backing_off', action: 'retry', integration_id: 'x', backing_off_until: new Date(Date.now() + 1_200_000).toISOString() }),
    ], [])
    renderWithProviders(<IntegrationHub onConfigure={() => {}} />)

    expect((await screen.findByTestId('status-tiktok')).getAttribute('data-status')).toBe('awaiting_credentials')
    expect(screen.getByTestId('status-meta').getAttribute('data-status')).toBe('expiring')
    expect(screen.getByTestId('expires-meta').textContent).toMatch(/3|٣/)
    expect(screen.getByTestId('backoff-google_ads')).toBeTruthy()
    expect(screen.getByTestId('action-meta').textContent).toContain('أعد الربط')
    expect(screen.getByTestId('action-snapchat').textContent).toContain('افحص')
  })

  it('tests a connection through its own endpoint and reports whether it answered', async () => {
    mockApi([channel({ key: 'snapchat', status: 'connected', action: 'test', test_via: 'ads' })], [])
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ ok: true } as never)
    renderWithProviders(<IntegrationHub onConfigure={() => {}} />)

    fireEvent.click(await screen.findByTestId('action-snapchat'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/ad-connections/snapchat/test', {}))
  })
})
