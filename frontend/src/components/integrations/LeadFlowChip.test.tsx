import { describe, expect, it } from 'vitest'
import { leadFlowTone } from './LeadFlowChip'

describe('leadFlowTone', () => {
  it('is off without a configured source, never a made-up state', () => {
    expect(leadFlowTone(undefined)).toBe('off')
    expect(leadFlowTone({ configured: false })).toBe('off')
  })

  it('reads an error before a lead, and waits when configured with nothing yet', () => {
    expect(leadFlowTone({ configured: true, last_error: 'token expired', events: 5 })).toBe('error')
    expect(leadFlowTone({ configured: true, needs_reconnect: true })).toBe('error')
    expect(leadFlowTone({ configured: true, events: 0, last_event_at: null })).toBe('waiting')
    expect(leadFlowTone({ configured: true, events: 3, last_event_at: '2026-12-20T10:00:00Z' })).toBe('ok')
  })
})
