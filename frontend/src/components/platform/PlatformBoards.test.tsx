import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { BusinessOverview } from './BusinessOverview'
import { TenantDetail } from './TenantDetail'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

vi.mock('./SubscriptionManager', () => ({ SubscriptionManager: () => <div data-testid="sub-stub" /> }))

const DASH = {
  companies: { total: 6, trialing: 2, active: 3, past_due: 0, suspended: 1, cancelled: 0, expired: 0, disabled: 0, new_last_30_days: 2, trials_ending_7_days: 1 },
  seats: { active: 14 },
  usage: { leads_last_30_days: 120, leads_total: 900 },
  plans: [{ key: 'starter', name: 'Starter', count: 4, is_priced: true }, { key: 'growth', name: 'Growth', count: 2, is_priced: false }],
  revenue: { mrr: null, paying_companies: 1, paying_unpriced: 1, invoices_paid_30_days: null },
  usage_alerts: [{ tenant: 'tid-1', name: 'Alpha Realty', meter: 'leads_per_month', used: 95, limit: 100, over: false }],
}

describe('the platform boards', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('draws companies by state and plans as two ring boards, money as a dash until it exists, and an alert as a card with an arrow', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DASH)
    renderWithProviders(<BusinessOverview />)

    expect(await screen.findByTestId('biz-states-board')).toBeInTheDocument()
    expect(screen.getByTestId('biz-plans-board')).toBeInTheDocument()
    // Absent money is a dash, never a zero.
    expect(screen.getByTestId('metric-mrr')).toHaveTextContent('—')
    // The unpriced company is a decision card, not a sentence in a list.
    expect(screen.getByTestId('biz-unpriced')).toHaveAttribute('data-state', 'awaiting_credentials')
    const alert = screen.getByTestId('biz-alerts').querySelector('li')
    expect(alert).toHaveAttribute('data-state', 'reconnect')
    expect(screen.getByTestId('biz-alert-open-tid-1')).toHaveAttribute('href', '/platform/companies/tid-1')
  })

  it('the compact board (the console home) leaves the money out', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DASH)
    renderWithProviders(<BusinessOverview compact />)

    await screen.findByTestId('biz-states-board')
    expect(screen.queryByTestId('metric-mrr')).toBeNull()
    expect(screen.queryByTestId('biz-unpriced')).toBeNull()
  })

  it('a company is a page: suspension is a decision card whose button changes the state through the API', async () => {
    const tenant = { id: 'tid-1', name: 'Alpha Realty', slug: 'alpha', is_active: true, users_count: 2, created_at: '2026-12-01T00:00:00Z', primary_color: null }
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/tenants/tid-1')) return { tenant, users: [{ id: 'u1', name: 'Test Admin', email: 'a@example.test', role: 'admin', is_active: true, is_owner: true, last_login_at: null }] }
      return { subscription: {}, invoices: [], plans: [] }
    })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<TenantDetail tenantId="tid-1" />)

    expect(await screen.findByTestId('tenant-detail')).toHaveTextContent('Alpha Realty')
    expect(screen.getByTestId('tenant-suspension-need')).toBeInTheDocument()
    expect(screen.getByTestId('owner-badge')).toBeInTheDocument()
    expect(screen.getByTestId('support-entry')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('tenant-toggle-active'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/tenants/tid-1', { is_active: false }))
  })

  it('taking a module from a person asks first, and giving it back does not', async () => {
    const tenant = { id: 'tid-1', name: 'Alpha Realty', slug: 'alpha', is_active: true, users_count: 2, created_at: '2026-12-01T00:00:00Z', primary_color: null }
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/tenants/tid-1')) return { tenant, users: [{ id: 'u2', name: 'Rep', email: 'r@example.test', role: 'sales', is_active: true, is_owner: false, last_login_at: null }] }
      if (path.endsWith('/access')) return { modules: [{ module: 'leads', allowed: true }, { module: 'reports', allowed: false }] }
      return { subscription: {}, invoices: [], plans: [] }
    })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<TenantDetail tenantId="tid-1" />)

    fireEvent.click(await screen.findByTestId('user-modules-u2'))
    fireEvent.click(await screen.findByTestId('user-module-leads'))
    expect(patch).not.toHaveBeenCalled()
    fireEvent.click(await screen.findByTestId('access-confirm-done'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/tenants/tid-1/users/u2/access', { module: 'leads', allowed: false }))

    fireEvent.click(await screen.findByTestId('user-module-reports'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/tenants/tid-1/users/u2/access', { module: 'reports', allowed: true }))
  })
})
