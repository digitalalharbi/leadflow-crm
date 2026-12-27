import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { ProposalCard } from './ProposalCard'
import { renderWithProviders } from '@/test/utils'
import type { Proposal } from '@/features/proposals'

const base: Proposal = {
  id: 'p1', action: 'pause', platform: 'meta', status: 'pending', payload: {}, reason: 'تكلفة العميل ارتفعت عن حدّك', expected_impact: 'يوفّر الصرف اليومي',
  proposed_by: 'agent', agent: 'campaign', proposer: null, decider: null, decided_at: null, decision_note: null, approval: 'manual',
  policy: { allowed: true, blocks: [], warnings: [], limits: {} }, error: null, executed_at: null, created_at: null,
  campaign: { id: 'c1', name: 'حملة اختبار', daily_budget_minor: 10000 }, ad_set: null, ad: null,
}

describe('ProposalCard', () => {
  it('shows the reason and the expected impact, and waits for a person: approve and reject are there', () => {
    renderWithProviders(<ProposalCard proposal={base} currency="SAR" />)
    const card = screen.getByTestId('proposal-card')
    expect(card).toHaveAttribute('data-status', 'pending')
    expect(card).toHaveAttribute('data-tone', 'warn')
    expect(card.textContent).toContain('تكلفة العميل ارتفعت عن حدّك')
    expect(card.textContent).toContain('يوفّر الصرف اليومي')
    expect(screen.getByTestId('proposal-approve')).toBeInTheDocument()
    expect(screen.getByTestId('proposal-reject')).toBeInTheDocument()
  })

  it('a blocked proposal lists why and cannot be approved; a decided one has no buttons', () => {
    const first = renderWithProviders(<ProposalCard proposal={{ ...base, status: 'blocked', policy: { allowed: false, blocks: ['over_ceiling'], warnings: [], limits: {} } }} currency="SAR" />)
    expect(screen.getByTestId('proposal-blocks')).toBeInTheDocument()
    expect(screen.queryByTestId('proposal-approve')).not.toBeInTheDocument()
    first.unmount()
    renderWithProviders(<ProposalCard proposal={{ ...base, status: 'executed' }} currency="SAR" />)
    expect(screen.queryByTestId('proposal-reject')).not.toBeInTheDocument()
  })
})

describe('ProposalCard effect', () => {
  it('shows the server-computed effect and that it waits', () => {
    renderWithProviders(<ProposalCard proposal={{ ...base, effect: { kind: 'update_budget', spends: true, customers_tied: 3, from: 10000, to: 11000, change_pct: 10, status_from: null, status_to: null } }} currency="SAR" />)
    expect(screen.getByTestId('proposal-effect').textContent).toContain('3')
    expect(screen.getByTestId('proposal-effect-pct').textContent).toContain('10')
  })
})
