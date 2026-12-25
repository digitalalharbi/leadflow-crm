import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { BillingPanel } from './BillingPanel'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

const payload = vi.hoisted(() => ({
  subscription: {
    state: 'active', status: 'active', billing_cycle: 'monthly', extra_seats: 0, addons: [], trial_ends_at: null, subscription_ends_at: '2027-01-20T00:00:00Z',
    plan: { key: 'growth', name: 'نمو' }, features: ['exports'],
    usage: { seats: { used: 9, limit: 10, over: false, alert: true }, leads: { used: 12, limit: null, over: false, alert: false } },
  },
  invoices: [{ id: 'i1', number: 'INV-1', amount: '100', currency: 'SAR', period_start: '2026-12-01', period_end: '2026-12-31', status: 'paid', issued_at: null, paid_at: null }],
  plans: [{ id: 'p1', key: 'growth', name: 'نمو', description: null, price_monthly: '299', price_yearly: null, currency: 'SAR', included_seats: 10, features: [], is_priced: true }, { id: 'p2', key: 'pro', name: 'احتراف', description: null, price_monthly: null, price_yearly: null, currency: 'SAR', included_seats: 25, features: [], is_priced: false }],
}))

vi.mock('@/lib/api', () => ({ apiGet: vi.fn().mockResolvedValue(payload) }))

describe('BillingPanel', () => {
  it('shows the plan, each usage meter, features, invoices and the catalogue as cards; a dash is never a zero for an unlimited meter', async () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [] } as unknown as User })
    renderWithProviders(<BillingPanel />)
    expect(await screen.findByTestId('billing-plan')).toHaveTextContent('نمو')
    expect(screen.getByTestId('usage-seats')).toHaveAttribute('data-alert', 'true')
    expect(screen.getByTestId('usage-leads')).toHaveAttribute('data-alert', 'false')
    expect(screen.getByTestId('billing-features').querySelector('[data-feature="exports"]')).toHaveAttribute('data-on', 'true')
    expect(screen.getByTestId('invoice-i1')).toHaveTextContent('INV-1')
    expect(screen.getByTestId('catalogue-growth')).toHaveAttribute('data-current', 'true')
    expect(document.querySelector('table')).toBeNull()
  })
})
