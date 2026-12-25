import { screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { BillingPanel } from './BillingPanel'

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockResolvedValue({
    subscription: {
      state: 'active', status: 'active', billing_cycle: 'monthly', extra_seats: 0, addons: [], features: ['exports'], plan: { key: 'growth', name: 'Growth' }, trial_ends_at: null, subscription_ends_at: null,
      usage: { seats: { used: 3, limit: 5, alert: true, over: false }, leads: { used: 10, limit: null, alert: false, over: false } },
    },
    invoices: [],
    plans: [
      { id: '1', key: 'growth', name: 'Growth', description: null, price_monthly: '100', price_yearly: null, currency: 'SAR', included_seats: 5, features: [], is_priced: true },
      { id: '2', key: 'pro', name: 'Pro', description: null, price_monthly: null, price_yearly: null, currency: 'SAR', included_seats: 10, features: [], is_priced: false },
    ],
  }),
}))

describe('subscription on the shared cards', () => {
  beforeEach(() => useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [] } as unknown as User }))

  it('draws usage and plans as cards, keeps the test ids, and marks the current plan', async () => {
    renderWithProviders(<BillingPanel />)

    expect(await screen.findByTestId('usage-seats')).toHaveAttribute('data-alert', 'true')
    expect(screen.getByTestId('usage-leads')).toHaveAttribute('data-over', 'false')
    expect(screen.getByTestId('catalogue-growth')).toHaveAttribute('data-tone', 'good')
    expect(screen.getByTestId('catalogue-pro')).toHaveAttribute('data-tone', 'neutral')
    expect(screen.getByTestId('billing-features').querySelector('[data-feature="exports"]')).toHaveAttribute('data-on', 'true')
  })
})
