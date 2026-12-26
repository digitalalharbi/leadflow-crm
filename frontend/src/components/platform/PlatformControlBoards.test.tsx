import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import { UsageBoard } from './UsageBoard'
import { ServiceCentre } from './ServiceCentre'
import { flattenChanges, SupportSessions } from './SupportAndAudit'
import { PlansManager } from './PlansManager'
import { AccessMatrix } from './AccessMatrix'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import * as readiness from '@/features/readiness'
import i18n from '@/i18n'

const meter = (used: number, limit: number | null) => ({ used, limit, alert: false, over: false })

const USAGE = {
  month: '2026-12',
  ai: { state: 'open', monthly_call_cap: 500, platform_calls: 20, plan_quotas: { starter: 10 } },
  workspaces: [{
    id: 'w1', name: 'Alpha Realty', plan: 'starter',
    ai: { used: 9, limit: 10, input_tokens: 100, output_tokens: 50, reason: null },
    meters: { seats: meter(2, 3), projects: meter(1, null), leads_per_month: meter(95, 100), storage_mb: meter(1, null) },
  }],
}

describe('the owner control boards', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('the quota sheet walks plan, value, confirm and saves the plan quota through the audited settings route', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/usage')) return USAGE
      return { plans: [{ id: 1, key: 'starter', name: 'Starter', is_active: true, limits: {}, features: [], included_seats: 3 }] }
    })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<UsageBoard />)

    expect(await screen.findByTestId('usage-board')).toBeInTheDocument()
    expect(screen.getByTestId('usage-cap')).toHaveTextContent('500')
    // Calls and tokens sit in one group; the spend limit is its own group and is a dash because the platform does not track it.
    expect(screen.getByTestId('usage-limit-group')).toContainElement(screen.getByTestId('usage-tokens'))
    expect(screen.getByTestId('usage-spend-group')).toContainElement(screen.getByTestId('usage-spend-cap'))
    expect(screen.getByTestId('usage-spend-cap')).toHaveTextContent('—')
    expect(screen.getByTestId('usage-tokens')).toHaveTextContent('150')
    fireEvent.click(screen.getByTestId('usage-edit'))
    fireEvent.click(await screen.findByTestId('quota-plan-starter'))
    await waitFor(() => expect(screen.getByTestId('quota-sheet-next')).not.toBeDisabled())
    fireEvent.click(screen.getByTestId('quota-sheet-next'))
    fireEvent.change(await screen.findByTestId('quota-value'), { target: { value: '25' } })
    fireEvent.click(screen.getByTestId('quota-sheet-next'))
    expect(await screen.findByTestId('quota-confirm')).toHaveTextContent('25')
    fireEvent.click(screen.getByTestId('quota-sheet-done'))

    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'ai.plan_quotas': JSON.stringify({ starter: 25 }) } }))
  })

  it('the service centre draws platform health with the failure class and never a raw message', async () => {
    vi.spyOn(readiness, 'fetchReadiness').mockResolvedValue({ items: [], infrastructure: [] } as never)
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/oauth-apps')) return { providers: [], services: [] }
      if (path.endsWith('/service-health')) {
        return { platforms: [{ platform: 'meta', connections: 2, live: 1, sandbox: 1, failing: 1, error_rate: 0.5, error_classes: { sign_in: 1 }, last_sync_ok_at: null, last_test_ok_at: null }] }
      }
      return { totals: { failed_24h: 0, failed_window: 0, classes: 0 }, worker_heartbeat_age_seconds: 5, classes: [], queues: [], window_days: 7, connection: 'redis' }
    })
    renderWithProviders(<ServiceCentre />)

    const card = await screen.findByTestId('health-meta')
    expect(card).toHaveTextContent('50%')
    expect(card).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('health-fix-meta')).toBeInTheDocument()
    // An older payload without the newer signals shows dashes, never zeros.
    expect(screen.getByTestId('health-token-meta')).toHaveTextContent('—')
    expect(screen.getByTestId('health-rejected')).toHaveTextContent('—')
    expect(screen.getByTestId('health-sending')).toHaveTextContent('—')
  })

  it('the health row shows the soonest token expiry, the rejected-signature count and the platform sending state', async () => {
    vi.spyOn(readiness, 'fetchReadiness').mockResolvedValue({ items: [], infrastructure: [] } as never)
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/oauth-apps')) return { providers: [], services: [] }
      if (path.endsWith('/service-health')) {
        return {
          platforms: [{ platform: 'snapchat', connections: 1, live: 1, sandbox: 0, failing: 0, error_rate: 0, error_classes: {}, last_sync_ok_at: null, last_test_ok_at: null, token_expires_at: '2027-01-02T00:00:00+00:00', tokens_expiring: 1 }],
          signatures: { rejected_7d: 4 }, sending: { state: 'failing', sent_7d: 2, failed_7d: 9 },
        }
      }
      return { totals: { failed_24h: 0, failed_window: 0, classes: 0 }, worker_heartbeat_age_seconds: 5, classes: [], queues: [], window_days: 7, connection: 'redis' }
    })
    renderWithProviders(<ServiceCentre />)

    expect(await screen.findByTestId('health-token-snapchat')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('health-token-snapchat')).not.toHaveTextContent('—')
    expect(screen.getByTestId('health-rejected')).toHaveTextContent('4')
    expect(screen.getByTestId('health-sending')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('health-sending')).toHaveTextContent('2 / 9')
  })

  it('flattenChanges shows name/value pairs, masks key-like names and clips long values', () => {
    const pairs = flattenChanges({ plan: { price: 10, api_key: 'sk-live-123' }, note: 'x'.repeat(120), tags: ['a', 'b'], gone: null })
    const map = Object.fromEntries(pairs)

    expect(map['plan.price']).toBe('10')
    expect(map['plan.api_key']).toBe('••••')
    expect(map.note).toHaveLength(81)
    expect(map.tags).toBe('a, b')
    expect(map.gone).toBe('—')
    expect(JSON.stringify(pairs)).not.toContain('sk-live-123')
  })

  it('a plan edit ends in a confirming step that names how many companies it touches, and the price change', async () => {
    const plan = { id: 7, key: 'starter', name: 'Starter', description: null, price_monthly: '10', price_yearly: null, extra_seat_price: null, currency: 'SAR', included_seats: 3, max_seats: null, limits: { projects: null, leads_per_month: null, storage_mb: null }, features: [], is_active: true, tenants_count: 4 }
    vi.spyOn(api, 'apiGet').mockResolvedValue({ plans: [plan] })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<PlansManager />)

    fireEvent.click(await screen.findByTestId('plan-edit-starter'))
    fireEvent.change(await screen.findByTestId('plan-price'), { target: { value: '15' } })
    fireEvent.click(screen.getByTestId('plan-sheet-next'))
    fireEvent.click(screen.getByTestId('plan-sheet-next'))
    fireEvent.click(screen.getByTestId('plan-sheet-next'))
    const confirm = await screen.findByTestId('plan-confirm')
    expect(confirm).toHaveTextContent('4')
    expect(confirm).toHaveTextContent('15')
    expect(patch).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('plan-sheet-done'))

    await waitFor(() => expect(patch).toHaveBeenCalled())
    expect(patch.mock.calls[0][0]).toBe('/super-admin/plans/7')
  })

  it('the access board draws a card per module and a role filter keeps only what that role opens', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      roles: ['admin', 'sales'],
      rows: [
        { module: 'leads', enabled: true, roles: { admin: true, sales: true } },
        { module: 'reports', enabled: true, roles: { admin: true, sales: false } },
      ],
    })
    renderWithProviders(<AccessMatrix tenantId="t1" />)

    expect(await screen.findByTestId('access-leads')).toHaveTextContent('2/2')
    expect(screen.getByTestId('access-reports')).toHaveTextContent('1/2')
    fireEvent.click(screen.getByTestId('access-role-sales'))
    expect(screen.queryByTestId('access-reports')).toBeNull()
    expect(screen.getByTestId('access-leads')).toBeInTheDocument()
  })

  it('ending a support session takes a confirming step before the API is called', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ sessions: [
      { id: 's1', tenant: { id: 't1', name: 'Alpha Realty' }, as: { name: 'A', email: 'a@example.test' }, by: { name: 'Owner' }, reason: 'help', started_at: '2026-12-25T00:00:00Z', expires_at: '2026-12-25T01:00:00Z', ended_at: null, ended_by: null, live: true },
    ] })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({})
    renderWithProviders(<SupportSessions />)

    expect(await screen.findByTestId('support-live-count')).toHaveTextContent('1')
    fireEvent.click(screen.getByTestId('support-revoke-s1'))
    expect(post).not.toHaveBeenCalled()
    fireEvent.click(await screen.findByTestId('support-confirm-done'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/impersonations/s1/revoke'))
  })
})

describe('the access board on an older company', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('a module nobody reaches and a very long custom role name stay inside the card and say so', async () => {
    const longRole = 'دور مخصص باسم طويل جدا جدا جدا جدا جدا جدا جدا جدا جدا'
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      roles: ['admin', 'custom_1'], custom_labels: { custom_1: longRole },
      rows: [{ module: 'leads', enabled: true, roles: { admin: true, custom_1: true } }, { module: 'exports', enabled: true, roles: {} }, { module: 'reports', enabled: false, roles: { admin: true } }],
    })
    renderWithProviders(<AccessMatrix tenantId="t1" />)
    const leads = await screen.findByTestId('access-leads')
    expect(leads).toHaveTextContent('2/2')
    // The roles that reach it are one clipped line; the whole line is on hover.
    expect(within(leads).getAllByTitle(new RegExp(longRole)).some((el) => el.classList.contains('truncate'))).toBe(true)
    expect(screen.getByTestId('access-exports')).toHaveTextContent('0/2')
    expect(screen.getByTestId('access-reports').querySelector('[data-enabled]')).toHaveAttribute('data-enabled', 'false')
  })
})
