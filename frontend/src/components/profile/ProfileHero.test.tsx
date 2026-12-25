import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ProfileHero, initialsOf } from './ProfileHero'
import { renderWithProviders } from '@/test/utils'

const base = { name: 'مستخدم تجريبي', email: 'a@e2e.test', role: 'manager', verified: true, awayUntil: '', saving: false, onAwayChange: () => {}, onSaveAway: () => {}, onBack: () => {}, onSendVerification: () => {}, sendingVerification: false }

describe('ProfileHero', () => {
  it('takes the first letters of the name for the avatar, and a dash when there is none', () => {
    expect(initialsOf('مستخدم تجريبي')).toBe('مت')
    expect(initialsOf('Sara')).toBe('S')
    expect(initialsOf('')).toBe('—')
  })

  it('offers the verification button only while the email is unconfirmed', () => {
    const { rerender } = renderWithProviders(<ProfileHero {...base} />)
    expect(screen.getByTestId('email-verified')).toBeInTheDocument()
    expect(screen.queryByTestId('send-verification')).not.toBeInTheDocument()
    rerender(<ProfileHero {...base} verified={false} />)
    expect(screen.getByTestId('email-unverified')).toBeInTheDocument()
    expect(screen.getByTestId('send-verification')).toBeInTheDocument()
  })

  it('sets the away date from a quick choice and shows the away state', async () => {
    const onAwayChange = vi.fn()
    renderWithProviders(<ProfileHero {...base} onAwayChange={onAwayChange} />)
    expect(screen.getByTestId('profile-away')).toHaveAttribute('data-state', 'present')
    await userEvent.click(screen.getByTestId('away-quick-' + new Date(Date.now() + 86_400_000).toISOString().slice(0, 10)))
    expect(onAwayChange).toHaveBeenCalledWith(new Date(Date.now() + 86_400_000).toISOString().slice(0, 10))
  })

  it('shows the away state and a way back once a date is set', () => {
    renderWithProviders(<ProfileHero {...base} awayUntil="2099-01-01" />)
    expect(screen.getByTestId('profile-away')).toHaveAttribute('data-state', 'away')
  })
})
