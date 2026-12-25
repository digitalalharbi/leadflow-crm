import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { AdCard, FeedbackLoop } from './CampaignDetail'

const feedback = {
  qualified: { sent: 4, pending: 1, unmatchable: 1 },
  appointment: { sent: 2 },
  won: {},
} as never

describe('Campaign feedback loop', () => {
  it('shows one card per outcome with sent over total', () => {
    render(<FeedbackLoop feedback={feedback} />)
    expect(screen.getByTestId('feedback-qualified').textContent).toContain('4/6')
    expect(screen.getByTestId('feedback-appointment').textContent).toContain('2/2')
  })

  it('colours the card by what needs doing: unmatched is bad, all sent is good', () => {
    render(<FeedbackLoop feedback={feedback} />)
    expect(screen.getByTestId('feedback-qualified').getAttribute('data-tone')).toBe('bad')
    expect(screen.getByTestId('feedback-appointment').getAttribute('data-tone')).toBe('good')
  })

  it('renders nothing when no outcome was ever reported', () => {
    const { container } = render(<FeedbackLoop feedback={{ qualified: {}, appointment: {}, won: {} } as never} />)
    expect(container.textContent).toBe('')
  })
})

describe('Campaign ad cards', () => {
  const ad = (fatigue: number | null) => ({ id: 'x', name: 'إعلان اسمه طويل جدًا جدًا جدًا جدًا جدًا', status: 'active', leads: 5, qualified: 2, cold: 1, ctr: null, cpql: null, fatigue, creative: null }) as never

  it('says replace for a tired ad, keep for a fresh one, and a dash when there is no signal', () => {
    const { rerender } = render(<AdCard ad={ad(60)} money={() => '—'} platform="meta" />)
    expect(screen.getByTestId('ad-verdict').getAttribute('data-tone')).toBe('warn')
    rerender(<AdCard ad={ad(10)} money={() => '—'} platform="meta" />)
    expect(screen.getByTestId('ad-verdict').getAttribute('data-tone')).toBe('good')
    rerender(<AdCard ad={ad(null)} money={() => '—'} platform="meta" />)
    expect(screen.getByTestId('ad-verdict').textContent).toContain('—')
    expect(screen.getByTitle(/إعلان اسمه طويل/)).toBeTruthy()
  })
})
