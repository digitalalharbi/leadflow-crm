import { describe, expect, it } from 'vitest'
import { sendStateOf, UNKNOWN_AFTER_MS } from './sendState'

const base = { direction: 'outbound', status: 'pending', created_at: '2026-12-25T10:00:00Z', scheduled_for: null, deferred: null, delivery: null, sent_at: null } as const
const at = (ms: number) => new Date('2026-12-25T10:00:00Z').getTime() + ms

describe('sendStateOf', () => {
  it('never claims delivery from acceptance', () => {
    expect(sendStateOf({ ...base, status: 'sent' }, at(1000))).toBe('accepted')
    expect(sendStateOf({ ...base, status: 'delivered' }, at(1000))).toBe('delivered')
    expect(sendStateOf({ ...base, status: 'read' }, at(1000))).toBe('read')
  })
  it('keeps a scheduled or held message queued however old it is', () => {
    expect(sendStateOf({ ...base, scheduled_for: '2026-12-30T10:00:00Z' }, at(10 * UNKNOWN_AFTER_MS))).toBe('queued')
    expect(sendStateOf({ ...base, deferred: { code: 'quiet_hours', until: null } }, at(10 * UNKNOWN_AFTER_MS))).toBe('queued')
  })
  it('makes a long-silent pending message unknown, not failed', () => {
    expect(sendStateOf(base, at(1000))).toBe('queued')
    expect(sendStateOf(base, at(UNKNOWN_AFTER_MS + 1))).toBe('unknown')
  })
  it('treats a bounce as failed, and inbound as no state', () => {
    expect(sendStateOf({ ...base, status: 'sent', delivery: 'bounced' }, at(1))).toBe('failed')
    expect(sendStateOf({ ...base, direction: 'inbound', status: 'received' }, at(1))).toBeNull()
  })
})
