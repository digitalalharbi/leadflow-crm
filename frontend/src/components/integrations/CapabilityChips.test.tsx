import { describe, expect, it, beforeAll } from 'vitest'
import { render, screen } from '@testing-library/react'
import { CapabilityChips } from './CapabilityChips'
import i18n from '@/i18n'
import type { CapabilityRow } from '@/features/integrationCapabilities'

const row = {
  oauth: { status: 'AWAITING_CREDENTIALS' },
  lead_pull: { status: 'IMPLEMENTED_NOT_VERIFIED' },
  webhook: { status: null, reason: 'platform_has_no_push' },
} as unknown as CapabilityRow

describe('CapabilityChips', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('shows one icon per capability with its status, and the reason for one that is not offered', () => {
    render(<CapabilityChips row={row} />)

    const chips = screen.getByTestId('capability-chips')
    expect(chips.querySelectorAll('[data-capability]')).toHaveLength(3)
    expect(chips.querySelector('[data-capability="oauth"]')).toHaveAttribute('data-status', 'AWAITING_CREDENTIALS')
    expect(chips.querySelector('[data-capability="webhook"]')).toHaveAttribute('data-status', 'none')
    expect(chips.querySelector('[data-capability="webhook"]')?.getAttribute('title')).toContain('المنصة ما ترسل لنا')
    // No sentence: only icons carry the meaning.
    expect(chips.textContent).toBe('')
  })

  it('renders nothing before the matrix has arrived', () => {
    const { container } = render(<CapabilityChips row={undefined} />)
    expect(container).toBeEmptyDOMElement()
  })
})
