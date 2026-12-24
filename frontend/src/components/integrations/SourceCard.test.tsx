import { describe, expect, it } from 'vitest'
import { fixFor } from './SourceCard'
import type { IntegrationCard } from '@/types/api'

const card = (over: Partial<IntegrationCard> & { error?: string }): IntegrationCard => ({
  provider: 'tiktok',
  required_credentials: [],
  approval_only: true,
  pulls_leads: true,
  status: 'connected',
  integration: { id: '1', provider: 'tiktok', last_error: over.error ?? null } as IntegrationCard['integration'],
  ...over,
})

describe('fixFor', () => {
  it('offers nothing while the source is healthy', () => {
    expect(fixFor(card({}))).toBeNull()
  })

  it('sends Meta back through its own approval screen', () => {
    expect(fixFor(card({ provider: 'meta', error: 'token expired' }))).toBe('reconnect')
  })

  it('sends a source that connects by approval back to its approval, never to a key form', () => {
    expect(fixFor(card({ error: 'invalid token' }))).toBe('reconnect')
  })

  it('retries a pulled source that has no keys to fix', () => {
    expect(fixFor(card({ approval_only: false, error: 'timeout' }))).toBe('retry')
  })

  it('issues a fresh link for a pushed source', () => {
    expect(fixFor(card({ approval_only: false, pulls_leads: false, error: 'x' }))).toBe('endpoint')
  })
})
