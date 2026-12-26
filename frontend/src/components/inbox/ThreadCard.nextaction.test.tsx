import { describe, expect, it } from 'vitest'
import { hasNextAction } from '@/components/ui/NextAction'

describe('inbox next_action payload', () => {
  it('is used only when the server sent an action', () => {
    expect(hasNextAction({ action: 'call_now', urgency: 'high', reason: 'ينتظر' })).toBe(true)
    expect(hasNextAction(null)).toBe(false)
    expect(hasNextAction(undefined)).toBe(false)
  })
})
