import { fireEvent, screen, waitFor } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { InboundSilenceCard } from './InboundSilenceCard'

const { patch } = vi.hoisted(() => ({ patch: vi.fn().mockResolvedValue({}) }))
vi.mock('@/lib/api', () => ({ apiPatch: patch, apiGet: vi.fn() }))

describe('InboundSilenceCard', () => {
  it('shows the chosen number as a pressed chip and no dropdown at all', () => {
    renderWithProviders(<InboundSilenceCard whatsapp={72} email={null} />)

    expect(screen.getByTestId('inbound-silence-chips-whatsapp_silent_after_hours-72')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('inbound-silence-chips-email_silent_after_hours-default')).toHaveAttribute('aria-checked', 'true')
    expect(document.querySelector('select')).toBeNull()
  })

  it('one tap saves the number, and the automatic chip sends null so the server measures it again', async () => {
    renderWithProviders(<InboundSilenceCard whatsapp={null} email={48} />)

    fireEvent.click(screen.getByTestId('inbound-silence-chips-whatsapp_silent_after_hours-168'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/settings', { whatsapp_silent_after_hours: 168 }))

    fireEvent.click(screen.getByTestId('inbound-silence-chips-email_silent_after_hours-default'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/settings', { email_silent_after_hours: null }))
  })
})
