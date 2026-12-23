import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { clockAt, SlaClock, spanOf } from './SlaClock'

const at = (minutesFromNow: number, target = 30) => ({ state: 'ok' as const, target_minutes: target, deadline: new Date(Date.now() + minutesFromNow * 60_000).toISOString(), minutes_left: minutesFromNow })

describe('SlaClock', () => {
  it('reads minutes, hours and days from the deadline', () => {
    expect(spanOf(12)).toEqual({ n: 12, unit: 'm' })
    expect(spanOf(-180)).toEqual({ n: 3, unit: 'h' })
    expect(spanOf(3000)).toEqual({ n: 2, unit: 'd' })
  })

  it('turns due soon in the last quarter of the target and breached after it', () => {
    const now = Date.now()
    expect(clockAt(at(25), now).state).toBe('ok')
    expect(clockAt(at(6), now).state).toBe('due_soon')
    expect(clockAt(at(-5), now).state).toBe('breached')
  })

  it('shows a dash, not a zero, when nobody owes an answer', () => {
    render(<SlaClock sla={null} />)
    expect(screen.getByTestId('inbox-sla-none')).toHaveTextContent('—')
  })

  it('shows how late a conversation is', () => {
    render(<SlaClock sla={at(-90)} />)
    expect(screen.getByTestId('inbox-sla')).toHaveAttribute('data-state', 'breached')
  })
})
