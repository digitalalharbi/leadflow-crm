import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { ContactCard } from './ContactCard'

const base = {
  first_attempt_at: null, first_reached_at: null, human_attempts: 0, automatic_messages: 3,
  last_attempt: null, last_inbound_at: null, consent: { whatsapp: true, email: true },
}

describe('ContactCard', () => {
  it('keeps automatic messages apart from the team and shows a dash, not a zero, for what never happened', () => {
    render(<ContactCard contact={base} />)
    expect(screen.getByTestId('contact-human').textContent).toBe('0')
    expect(screen.getByTestId('contact-auto').textContent).toBe('3')
    expect(screen.getByTestId('contact-first-attempt').textContent).toBe('—')
    expect(screen.getByTestId('contact-first-reached').textContent).toBe('—')
    expect(screen.getByTestId('contact-last').textContent).toBe('—')
    expect(screen.queryByTestId('contact-consent')).toBeNull()
  })

  it('says which channel the customer refused', () => {
    render(<ContactCard contact={{ ...base, consent: { whatsapp: false, email: true } }} />)
    expect(screen.getByTestId('contact-consent').textContent).toContain('واتساب')
  })
})
