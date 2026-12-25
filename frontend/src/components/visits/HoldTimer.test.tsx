import '@/i18n'
import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { HoldTimer, holdLeft } from './HoldTimer'

const NOW = Date.parse('2026-12-25T10:00:00Z')

describe('HoldTimer', () => {
  it('counts the time left and marks under a day as urgent', () => {
    expect(holdLeft('2026-12-25T13:00:00Z', NOW).hours).toBe(3)
    render(<HoldTimer reservedAt="2026-12-24T13:00:00Z" expiresAt="2026-12-25T13:00:00Z" now={NOW} />)
    expect(screen.getByTestId('hold-timer').dataset.urgent).toBe('true')
  })

  it('is calm with days left and draws nothing without an expiry', () => {
    const { rerender } = render(<HoldTimer reservedAt="2026-12-24T10:00:00Z" expiresAt="2026-12-30T10:00:00Z" now={NOW} />)
    expect(screen.getByTestId('hold-timer').dataset.urgent).toBe('false')
    rerender(<HoldTimer reservedAt={null} expiresAt={null} now={NOW} />)
    expect(screen.queryByTestId('hold-timer')).toBeNull()
  })
})
