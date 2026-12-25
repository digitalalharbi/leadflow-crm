import { describe, expect, it } from 'vitest'
import { ApiError } from '@/lib/apiError'
import { categoryOf, categoryOfRequest, categoryOfText, channelState, isReceiving, reasonOf, summarize } from './integrationCommand'
import type { HubChannel } from './integrationHub'

const channel = (over: Partial<HubChannel>): HubChannel => ({
  key: 'meta', kind: 'lead_source', tone: 'ok', state: null, last_sync_at: null, last_event_at: null, next_run_at: null, rows_in: null, rows_out: null, failed: 0, error: null,
  action: 'none', can_pause: false, paused: false, integration_id: null, status: 'connected', expires_at: null, backing_off_until: null, oauth_available: null, test_via: null, ...over,
})

describe('integration command logic', () => {
  it('names a failure by its category, falling back to the older group', () => {
    expect(categoryOf({ group: 'auth', category: 'permission' })).toBe('permission')
    expect(categoryOf({ group: 'network' })).toBe('timeout')
    expect(categoryOf({ group: 'other' })).toBe('unknown')
    expect(categoryOfText('403 Forbidden: missing scope')).toBe('permission')
    expect(categoryOfText('Operation timed out')).toBe('timeout')
  })

  it('names a request that did not come back, never a generic failure', () => {
    expect(categoryOfRequest(new ApiError('forbidden', 403))).toBe('permission')
    expect(categoryOfRequest(new ApiError('timeout', 0))).toBe('timeout')
    expect(categoryOfRequest(new ApiError('server', 500))).toBe('server')
    expect(categoryOfRequest(new ApiError('unauthenticated', 401))).toBe('credential')
  })

  it('separates connected from receiving', () => {
    expect(channelState(channel({}))).toBe('connected')
    expect(isReceiving(channel({}))).toBe(false)
    expect(isReceiving(channel({ rows_in: 4 }))).toBe(true)
    expect(isReceiving(channel({ rows_in: 4, failed: 1 }))).toBe(false)
  })

  it('leaves readiness empty, not zero, when nothing is connected', () => {
    const idle = [channel({ status: 'idle', tone: 'idle' })]
    expect(summarize(idle, { received: null, lastReceivedAt: null }, 0).readiness).toBeNull()

    const mixed = [channel({ rows_in: 3 }), channel({ key: 'tiktok' })]
    const s = summarize(mixed, { received: 3, lastReceivedAt: '2026-12-25T10:00:00Z' }, 2)
    expect(s.readiness).toBe(50)
    expect(s.attention).toBe(2)
    expect(s.lastSuccessAt).toBe('2026-12-25T10:00:00Z')
  })

  it('carries the server count of channels waiting for the owner, and null on an older server', () => {
    const idle = [channel({ status: 'idle', tone: 'idle' })]
    expect(summarize(idle, { received: null, lastReceivedAt: null }, 0, 9).waitingOwner).toBe(9)
    expect(summarize(idle, { received: null, lastReceivedAt: null }, 0).waitingOwner).toBeNull()
  })

  it('explains a channel only by what the hub really tracks', () => {
    const now = Date.parse('2026-12-25T12:00:00Z')

    expect(reasonOf(channel({ status: 'awaiting_credentials', oauth_available: false }), now)?.key).toBe('appMissing')
    expect(reasonOf(channel({ status: 'connected', missing_scopes: ['r_ads_reporting'] }), now)).toEqual({ key: 'scopes', at: null, detail: 'r_ads_reporting' })
    expect(reasonOf(channel({ status: 'connected', missing_scopes: [] }), now)).toBeNull()
    expect(reasonOf(channel({ status: 'connected', missing_scopes: null }), now)).toBeNull()
    expect(reasonOf(channel({ status: 'reconnect', expires_at: '2026-12-24T00:00:00Z' }), now)).toEqual({ key: 'tokenExpired', at: '2026-12-24T00:00:00Z' })
    expect(reasonOf(channel({ status: 'reconnect', expires_at: null }), now)?.key).toBe('reauth')
    expect(reasonOf(channel({ status: 'backing_off', backing_off_until: '2026-12-25T13:00:00Z' }), now)?.key).toBe('backoff')
    expect(reasonOf(channel({ status: 'connected' }), now)).toBeNull()
    expect(reasonOf(channel({ status: 'awaiting_credentials', oauth_available: null }), now)).toBeNull()
  })
})
