import { describe, expect, it } from 'vitest'
import { countStates, fromApp, fromCapability, fromHub, fromProvider, worstOf, CONN_STATES, CONN_SEVERITY } from './connState'

describe('the one connection vocabulary', () => {
  it('maps every hub status into it', () => {
    expect(fromHub('failing')).toBe('error')
    expect(fromHub('backing_off')).toBe('error')
    expect(fromHub('expiring')).toBe('reconnect')
    expect(fromHub('awaiting_credentials')).toBe('awaiting_credentials')
    expect(fromHub(null)).toBe('idle')
  })

  it('maps the owner console words', () => {
    expect(fromProvider('AWAITING_PROVIDER_APPROVAL')).toBe('awaiting_provider_approval')
    expect(fromProvider('CLOSED')).toBe('paused')
    expect(fromProvider('READY_TO_CONNECT')).toBe('idle')
    expect(fromApp('missing')).toBe('awaiting_credentials')
    expect(fromApp('awaiting_review')).toBe('awaiting_provider_approval')
    expect(fromApp('ready')).toBe('connected')
    expect(fromCapability('BLOCKED_EXTERNAL')).toBe('awaiting_provider_approval')
  })

  it('rolls up to the worst state, and an empty set is never "connected"', () => {
    expect(worstOf(['connected', 'error', 'idle'])).toBe('error')
    expect(worstOf(['connected', 'awaiting_credentials'])).toBe('awaiting_credentials')
    expect(worstOf([])).toBe('idle')
  })

  it('counts only the states that occur, in vocabulary order', () => {
    expect(countStates(['idle', 'connected', 'connected'])).toEqual([{ state: 'connected', count: 2 }, { state: 'idle', count: 1 }])
  })

  it('gives every state a severity', () => {
    for (const state of CONN_STATES) expect(CONN_SEVERITY[state]).toBeTypeOf('number')
  })
})
