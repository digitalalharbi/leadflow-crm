import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { LeadCard } from './LeadCard'
import { renderWithProviders } from '@/test/utils'
import type { LeadListItem } from '@/types/api'

vi.mock('@/features/conversations', () => ({ fetchWhatsappCapability: () => Promise.resolve({ can_send: false }) }))

const lead = {
  id: 'lead-1',
  full_name: 'عميل تجريبي',
  phone: '0500000000',
  whatsapp: '0500000000',
  email: 'x@example.test',
  language: null,
  city: null,
  status: 'contacted',
  temperature: 'hot',
  score: 70,
  platform: 'snapchat',
  campaign_name: 'حملة تجريبية',
  project: null,
  assignee: null,
  next_follow_up_at: null,
  is_overdue: false,
  created_at: '2026-12-20T10:00:00Z',
} as LeadListItem

describe('LeadCard', () => {
  it('merges who, source, owner state and the six one-tap actions in one card', () => {
    renderWithProviders(<LeadCard lead={lead} selected={false} onToggle={() => undefined} />)

    expect(screen.getByText('عميل تجريبي')).toBeInTheDocument()
    expect(screen.getByTitle(/حملة تجريبية/)).toBeInTheDocument()
    expect(screen.getByTestId('lead-card-actions').children).toHaveLength(6)
    expect(screen.getByTestId('lead-card-actions').querySelectorAll('select')).toHaveLength(0)
  })

  it('calls through the real dialer link and opens the follow-up sheet with chips, not a list', () => {
    renderWithProviders(<LeadCard lead={lead} selected={false} onToggle={() => undefined} />)

    expect(screen.getAllByRole('link').some((a) => a.getAttribute('href') === 'tel:0500000000')).toBe(true)

    fireEvent.click(screen.getAllByRole('button').filter((b) => b.getAttribute('title') === 'متابعة')[0])
    expect(screen.getByTestId('lead-quick-sheet')).toBeInTheDocument()
    expect(screen.getByTestId('quick-sheet-time-tomorrow')).toBeInTheDocument()
    expect(document.querySelector('select')).toBeNull()
  })

  it('disables email when the lead has none', () => {
    renderWithProviders(<LeadCard lead={{ ...lead, email: null }} selected={false} onToggle={() => undefined} />)

    expect(screen.getByLabelText('إيميل').className).toContain('pointer-events-none')
  })

  it('draws the first-contact ring only while the clock runs, red once late', () => {
    const { rerender } = renderWithProviders(<LeadCard lead={{ ...lead, status: 'new', sla: { target_minutes: 30, elapsed_minutes: 95, breached: true } }} selected={false} onToggle={() => undefined} />)
    expect(screen.getByTestId('sla-ring')).toHaveAttribute('data-state', 'late')

    rerender(<LeadCard lead={{ ...lead, sla: null }} selected={false} onToggle={() => undefined} />)
    expect(screen.queryByTestId('sla-ring')).toBeNull()
  })

  it('moves the stage from the card and refuses Lost until a reason is picked', async () => {
    renderWithProviders(<LeadCard lead={lead} selected={false} onToggle={() => undefined} />)

    fireEvent.click(screen.getByTestId('lead-card-stage'))
    expect(screen.getByTestId('quick-stage-sheet')).toBeInTheDocument()
    expect(screen.getByTestId('stage-apply')).toBeDisabled()

    fireEvent.click(screen.getByTestId('quick-stage-lost'))
    expect(screen.getByTestId('stage-apply')).toBeDisabled()
    expect(screen.getByTestId('quick-lost-reason')).toBeInTheDocument()
    expect(document.querySelector('select')).toBeNull()
  })
})
