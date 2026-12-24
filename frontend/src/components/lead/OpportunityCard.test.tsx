import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { OpportunityCard } from './OpportunityCard'
import * as realEstate from '@/features/realEstate'
import type { Opportunity } from '@/features/realEstate'

const base = (over: Partial<Opportunity> = {}): Opportunity => ({
  lead: { id: 'l1', full_name: 'Customer', status: 'contacted' },
  project: { id: 'p1', name: 'Project A', template: 'real_estate' },
  template: true,
  interest: { kind: 'buy', property_type: null, unit_type: null, district: null, bedrooms: null, area_sqm: null, budget_min: null, budget_max: null, timeline: null, financing: null, payment_method: null, consent_note: null },
  priority: { level: null, points: 0, basis: 'declared_rules_v1', reasons: [] },
  unit: null,
  candidates: [],
  value: { expected: null, reserved: null, realised: null },
  visits: [],
  reservation: null,
  today_task: null,
  loss: null,
  milestones: [
    { key: 'inbound', at: '2027-01-01T08:00:00Z', applies: true }, { key: 'first_attempt', at: '2027-01-01T09:00:00Z', applies: true },
    { key: 'contacted', at: null, applies: false }, { key: 'qualified', at: null, applies: true }, { key: 'visit_booked', at: null, applies: true },
    { key: 'visit_done', at: '2027-01-03T08:00:00Z', applies: true, result: 'no_show' }, { key: 'negotiation', at: null, applies: true },
    { key: 'reservation', at: null, applies: true }, { key: 'closed', at: null, applies: true },
  ],
  next_stage: 'qualified',
  steps: [],
  confirmed_revenue: null,
  history: [],
  ...over,
})

function show(opportunity: Opportunity) {
  vi.spyOn(realEstate, 'fetchOpportunity').mockResolvedValue(opportunity)
  render(<QueryClientProvider client={new QueryClient()}><OpportunityCard leadId="l1" /></QueryClientProvider>)
}

describe('the real-estate opportunity card', () => {
  it('shows nothing for a project that does not use the template', async () => {
    show(base({ template: false }))
    await waitFor(() => expect(realEstate.fetchOpportunity).toHaveBeenCalled())
    expect(screen.queryByTestId('opportunity-card')).toBeNull()
  })

  it('keeps expected, reserved and realised apart and shows a dash for what nobody entered', async () => {
    show(base({ value: { expected: 700000, reserved: null, realised: null } }))
    await screen.findByTestId('opportunity-card')

    expect(screen.getByTestId('opp-value-expected').textContent).toContain('700')
    expect(screen.getByTestId('opp-value-reserved').textContent).toContain('—')
    expect(screen.getByTestId('opp-value-realised').textContent).toContain('—')
  })

  it('marks a missed visit as a miss, a switched-off step as skipped, and the next step as next', async () => {
    show(base())
    await screen.findByTestId('opp-milestones')

    expect(screen.getByTestId('opp-step-visit_done')).toHaveAttribute('data-state', 'done')
    expect(screen.getByTestId('opp-step-visit_done').textContent).toMatch(/لم يحضر|No show/)
    expect(screen.getByTestId('opp-step-contacted')).toHaveAttribute('data-state', 'skipped')
    expect(screen.getByTestId('opp-step-qualified')).toHaveAttribute('data-state', 'next')
  })

  it('says a held unit cannot be offered and never reads an unconfirmed one as confirmed', async () => {
    show(base({ unit: { id: 'u1', code: 'A-1', title: null, status: 'reserved', price: 900000, unit_type: null, availability: { source: 'manual', verified_at: null, verified: false }, can_offer: false } }))

    expect(await screen.findByTestId('opp-cannot-offer')).toBeInTheDocument()
    expect(screen.getByTestId('opp-unit-A-1').querySelector('[title]')).not.toBeNull()
  })

  it('collapses a long history and opens it on a press', async () => {
    const history = Array.from({ length: 8 }, (_, i) => ({ type: 'status_changed', at: `2027-01-0${i + 1}T08:00:00Z`, by: null, from: 'new', to: 'contacted', note: null }))
    show(base({ history }))
    await screen.findByTestId('opp-history')

    expect(screen.getByTestId('opp-history').querySelectorAll('li')).toHaveLength(5)
    fireEvent.click(screen.getByTestId('opp-history-toggle'))
    expect(screen.getByTestId('opp-history').querySelectorAll('li')).toHaveLength(8)
  })
})
