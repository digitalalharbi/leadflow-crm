import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { RoleCard, areasHeld } from './RoleCard'
import { renderWithProviders } from '@/test/utils'

describe('RoleCard', () => {
  it('counts the areas a role touches; a locked role holds them all', () => {
    const resources = ['leads', 'reports', 'settings']
    expect(areasHeld({ leads: ['view'], reports: [] }, resources, false)).toBe(1)
    expect(areasHeld({}, resources, true)).toBe(3)
  })

  it('shows areas and people, marks the selected card, and is one press', async () => {
    const onSelect = vi.fn()
    renderWithProviders(<RoleCard testId="access-role-x" name="دور تجريبي" custom locked={false} held={2} total={4} people={3} selected onSelect={onSelect} />)
    const card = screen.getByTestId('access-role-x')
    expect(card).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByTestId('access-role-x-areas').textContent).toBe('2/4')
    await userEvent.click(card)
    expect(onSelect).toHaveBeenCalledTimes(1)
  })
})
