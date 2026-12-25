import { describe, expect, it } from 'vitest'
import { platformHealth } from './campaigns'

const now = Date.parse('2026-12-25T12:00:00Z')

describe('platformHealth reads evidence, never the connected flag alone', () => {
  it('is nothing for a platform that is not connected', () => {
    expect(platformHealth({ connected: false, last_synced_at: null, last_error: null }, now)).toBeNull()
  })
  it('is unknown, not ok, before the first sync', () => {
    expect(platformHealth({ connected: true, last_synced_at: null, last_error: null }, now)).toBe('unknown')
  })
  it('is ok only after a sync in the last 48 hours with no error', () => {
    expect(platformHealth({ connected: true, last_synced_at: '2026-12-24T12:00:00Z', last_error: null }, now)).toBe('ok')
    expect(platformHealth({ connected: true, last_synced_at: '2026-12-22T11:00:00Z', last_error: null }, now)).toBe('stale')
  })
  it('an open error wins over a recent sync', () => {
    expect(platformHealth({ connected: true, last_synced_at: '2026-12-25T11:00:00Z', last_error: 'token expired' }, now)).toBe('error')
  })
})
