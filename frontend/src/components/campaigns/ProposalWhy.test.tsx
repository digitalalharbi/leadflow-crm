import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { ProposalWhy } from './ProposalWhy'
import { renderWithProviders } from '@/test/utils'
import type { ProposalWhyData } from '@/features/proposals'

const why: ProposalWhyData = { reason: 'لا مؤهلين', evidence: { action: 'pause', leads: 20, qualified: 4 }, sample: 20, confidence: 'medium', window_days: 14, link: '/leads?campaign_ref=abc', uses_ai: false }

describe('ProposalWhy', () => {
  it('shows the reason, the counts, the window and the confidence, and the count opens its list', () => {
    renderWithProviders(<ProposalWhy why={why} />)
    expect(screen.getByTestId('proposal-why-reason')).toHaveTextContent('لا مؤهلين')
    expect(screen.getByTestId('proposal-why-leads')).toHaveAttribute('href', '/leads?campaign_ref=abc')
    expect(screen.getByTestId('proposal-why-leads').textContent).toContain('20')
    expect(screen.getByTestId('proposal-why-qualified').textContent).toContain('4')
    expect(screen.getByTestId('proposal-why')).toHaveAttribute('data-confidence', 'medium')
    expect(screen.getByTestId('proposal-why').querySelectorAll('select, textarea')).toHaveLength(0)
  })

  it('without a campaign the count is a plain mark, not a link, and low confidence says so', () => {
    renderWithProviders(<ProposalWhy why={{ ...why, link: null, confidence: 'low', sample: 0, evidence: { action: 'pause', leads: 0, qualified: 0 } }} />)
    expect(screen.getByTestId('proposal-why-leads')).not.toHaveAttribute('href')
    expect(screen.getByTestId('proposal-why')).toHaveAttribute('data-confidence', 'low')
  })
})
