import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { DealClosingPanel, holdLeft } from './DealClosingPanel'
import * as realEstate from '@/features/realEstate'
import type { DealStep, Opportunity } from '@/features/realEstate'

vi.mock('@/stores/auth', async (orig) => {
  const actual = await orig<typeof import('@/stores/auth')>()

  return { ...actual, useAuth: (select: (s: unknown) => unknown) => select({ user: { id: 'u', role: 'admin', permissions: ['revenue.view', 'leads.execute'] } }) }
})

const step = (over: Partial<DealStep>): DealStep => ({ id: 's1', kind: 'offer', status: 'open', moves: ['accept', 'reject', 'withdraw'], amount: 750000, valid_until: null, reason: null, note: null, decided_at: null, created_at: null, by: null, property: null, ...over })
const opp = (over: Partial<Opportunity>): Opportunity => ({ lead: { id: 'l1', full_name: 'C', status: 'negotiation' }, unit: null, steps: [], confirmed_revenue: null, ...over } as Opportunity)

function show(o: Opportunity) {
  render(<QueryClientProvider client={new QueryClient()}><DealClosingPanel o={o} /></QueryClientProvider>)
}

describe('closing a deal on the opportunity', () => {
  it('counts the days left on a hold and has no clock for a confirmed one', () => {
    const now = new Date('2027-01-01T00:00:00Z').getTime()
    expect(holdLeft('2027-01-04T00:00:00Z', now)).toBe(3)
    expect(holdLeft(null, now)).toBeNull()
  })

  it('offers only the moves the server allows and asks for a reason before a refusal is sent', async () => {
    const decide = vi.spyOn(realEstate, 'decideDealStep').mockResolvedValue([])
    show(opp({ steps: [step({})] }))

    expect(screen.queryByTestId('deal-new-offer')).toBeNull() // an open offer is already there
    fireEvent.click(screen.getByTestId('deal-move-offer-reject'))
    const send = screen.getByTestId('deal-send') as HTMLButtonElement
    expect(send.disabled).toBe(true)

    fireEvent.change(screen.getByTestId('deal-reason'), { target: { value: 'السعر مرتفع' } })
    expect(send.disabled).toBe(false)
    fireEvent.click(send)
    await waitFor(() => expect(decide).toHaveBeenCalledWith('l1', 's1', { decision: 'reject', reason: 'السعر مرتفع', days: undefined, deal_value: undefined }))
  })

  it('closes a sale only with a typed figure', async () => {
    const decide = vi.spyOn(realEstate, 'decideDealStep').mockResolvedValue([])
    show(opp({ steps: [step({ id: 'b1', kind: 'booking', status: 'accepted', moves: ['close', 'cancel'], amount: null })] }))

    fireEvent.click(screen.getByTestId('deal-move-booking-close'))
    expect((screen.getByTestId('deal-send') as HTMLButtonElement).disabled).toBe(true)
    fireEvent.change(screen.getByTestId('deal-sale-value'), { target: { value: '765000' } })
    fireEvent.click(screen.getByTestId('deal-send'))
    await waitFor(() => expect(decide).toHaveBeenCalledWith('l1', 'b1', expect.objectContaining({ decision: 'close', deal_value: 765000 })))
  })

  it('does not offer to start a deal on a closed customer, and shows the confirmed revenue as a figure', () => {
    show(opp({ lead: { id: 'l1', full_name: 'C', status: 'won' }, confirmed_revenue: { amount: 700000, confirmed_at: null } }))
    expect(screen.queryByTestId('deal-actions')).toBeNull()
    expect(screen.getByTestId('deal-revenue-confirmed').textContent).toContain('700')
    expect(screen.queryByTestId('deal-confirm-revenue')).toBeNull()
  })

  it('asks a won customer with no confirmed revenue to confirm it', () => {
    show(opp({ lead: { id: 'l1', full_name: 'C', status: 'won' } }))
    expect(screen.getByTestId('deal-confirm-revenue')).toBeTruthy()
  })
})
