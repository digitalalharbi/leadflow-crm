import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { CompareToggle } from './CompareToggle'

describe('compare toggle', () => {
  it('flips the choice, and is off and disabled when there is no earlier period', async () => {
    await i18n.changeLanguage('ar')
    const change = vi.fn()
    const { unmount } = renderWithProviders(<CompareToggle value onChange={change} />)
    expect(screen.getByTestId('report-compare').getAttribute('aria-pressed')).toBe('true')
    fireEvent.click(screen.getByTestId('report-compare'))
    expect(change).toHaveBeenCalledWith(false)
    unmount()
    renderWithProviders(<CompareToggle value onChange={change} disabled />)
    expect(screen.getByTestId('report-compare').getAttribute('aria-pressed')).toBe('false')
    expect((screen.getByTestId('report-compare') as HTMLButtonElement).disabled).toBe(true)
  })
})
