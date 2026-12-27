import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { ProposalOutcome } from './ProposalOutcome'
import { renderWithProviders } from '@/test/utils'
import type { ProposalOutcomeData } from '@/features/proposals'

const links = { before_leads: '/leads?a=1', before_qualified: '/leads?a=2', after_leads: '/leads?a=3', after_qualified: '/leads?a=4' }

describe('ProposalOutcome', () => {
  it('shows a dash, not a zero, for the reading not taken yet and says when it will be', () => {
    const o: ProposalOutcomeData = { state: 'waiting', window_days: 7, before: { leads: 0, qualified: 0 }, after: null, leads_change: null, qualified_change: null, links: { ...links, after_leads: null, after_qualified: null } }
    renderWithProviders(<ProposalOutcome outcome={o} />)
    expect(screen.getByTestId('proposal-outcome-after-leads')).toHaveTextContent('—')
    expect(screen.getByTestId('proposal-outcome-after-qualified')).toHaveTextContent('—')
    expect(screen.getByTestId('proposal-outcome-before-leads')).toHaveTextContent('0')
    expect(screen.getByTestId('proposal-outcome-waiting')).toBeInTheDocument()
  })

  it('shows both readings and each number opens its list', () => {
    const o: ProposalOutcomeData = { state: 'measured', window_days: 7, before: { leads: 6, qualified: 2 }, after: { leads: 9, qualified: 4 }, leads_change: 3, qualified_change: 2, links }
    renderWithProviders(<ProposalOutcome outcome={o} />)
    expect(screen.getByTestId('proposal-outcome-after-leads')).toHaveAttribute('href', '/leads?a=3')
    expect(screen.getByTestId('proposal-outcome-before-qualified')).toHaveAttribute('href', '/leads?a=2')
    expect(screen.getByTestId('proposal-outcome-after-qualified')).toHaveTextContent('4')
    expect(screen.queryByTestId('proposal-outcome-waiting')).not.toBeInTheDocument()
  })

  it('draws nothing for a proposal that has no outcome', () => {
    renderWithProviders(<ProposalOutcome outcome={null} />)
    expect(screen.queryByTestId('proposal-outcome')).not.toBeInTheDocument()
  })
})
