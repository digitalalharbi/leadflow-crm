import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { BusinessOverview } from './BusinessOverview'
import { OrganizationsBoard } from './OrganizationsBoard'
import { QueueBoard, type QueueBoardData } from './QueueBoard'
import { PlatformAuditList } from './SupportAndAudit'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const DASH = {
  companies: { total: 6, trialing: 2, active: 3, past_due: 0, suspended: 1, cancelled: 0, expired: 0, disabled: 0, new_last_30_days: 2, trials_ending_7_days: 1 },
  seats: { active: 14 },
  usage: { leads_last_30_days: 120, leads_total: 900 },
  plans: [{ key: 'starter', name: 'Starter', count: 4, is_priced: true }, { key: 'growth', name: 'Growth', count: 2, is_priced: false }],
  revenue: { mrr: null, paying_companies: 0, paying_unpriced: 0, invoices_paid_30_days: null },
  usage_alerts: [],
}

describe('every number on the owner board does something', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar'); Element.prototype.scrollTo = vi.fn() })
  beforeEach(() => vi.restoreAllMocks())

  it('the business board opens the list it counts: plan and state rows and the new-in-30-days pill link to the companies board, and numbers with no list are gone', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DASH)
    renderWithProviders(<BusinessOverview />)

    await screen.findByTestId('biz-states-board')
    expect(screen.getByTestId('metric-new').closest('a')).toHaveAttribute('href', '/platform?new=1')
    expect(screen.getByTestId('metric-mrr').closest('a')).toHaveAttribute('href', '/platform/plans')
    expect(screen.queryByTestId('biz-seats')).toBeNull()
    expect(screen.queryByTestId('biz-leads')).toBeNull()
    expect(screen.getByTestId('ranked-link-starter')).toHaveAttribute('href', '/platform?plan=starter')
    expect(screen.getByTestId('ranked-link-active')).toHaveAttribute('href', '/platform?status=active')
  })

  it('the companies board takes those filters from the address and sends them to the server; a chip drops one', async () => {
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue({ cards: [], meta: { total: 0, page: 1, per_page: 24, last_page: 1 }, counts: { all: 0, health: { healthy: 0, quiet: 0, attention: 0, suspended: 0 }, renewal: { lapsed: 0, soon: 0, later: 0, open: 0 }, plans: {} }, plans: [] })
    renderWithProviders(<OrganizationsBoard onOpen={() => {}} />, { route: '/platform?status=trialing&new=1&plan=starter' })

    await waitFor(() => expect(get).toHaveBeenCalledWith('/super-admin/organizations/board', expect.objectContaining({ status: 'trialing', new: 1, plan: 'starter' })))
    fireEvent.click(await screen.findByTestId('org-status-chip'))
    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/super-admin/organizations/board', expect.objectContaining({ status: undefined, new: 1 })))
  })

  it('on the queue board the failed-24h pill narrows to the classes that failed today, and the classes pill clears it', async () => {
    const now = new Date().toISOString()
    const data: QueueBoardData = {
      window_days: 7, connection: 'redis', worker_heartbeat_age_seconds: 5, totals: { failed_24h: 2, failed_window: 3, classes: 2 }, queues: [],
      classes: [
        { job: 'FreshJob', queue: 'default', count_24h: 2, count_window: 2, last_failed_at: now, reason: 'x', hourly: Array(24).fill(0), recent: [] },
        { job: 'OldJob', queue: 'default', count_24h: 0, count_window: 1, last_failed_at: new Date(Date.now() - 3 * 86_400_000).toISOString(), reason: 'y', hourly: Array(24).fill(0), recent: [] },
      ],
    }
    vi.spyOn(api, 'apiGet').mockResolvedValue(data)
    renderWithProviders(<QueueBoard />)

    await screen.findByTestId('queue-class-OldJob')
    fireEvent.click(screen.getByTestId('queue-failed-24h-action'))
    expect(screen.queryByTestId('queue-class-OldJob')).toBeNull()
    expect(screen.getByTestId('queue-class-FreshJob')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('queue-classes-action'))
    expect(screen.getByTestId('queue-class-OldJob')).toBeInTheDocument()
  })
  it('the priority chip asks the server to rank every company and each card says why it is there', async () => {
    const card = { id: 'c1', name: 'Alpha', slug: 'alpha', system_name: null, logo_url: null, color: null, plan: { key: 'starter', name: 'Starter' }, is_active: true, status: 'past_due', state: 'past_due', health: 'attention', reasons: ['past_due', 'over_limit'], priority: 92, seats: { used: 3, limit: 2 }, usage: { projects: { used: 1, limit: null }, leads_per_month: { used: 1, limit: null }, storage_mb: { used: 0, limit: null } }, pulse: Array(14).fill(0), leads_14d: 0, last_lead_at: null, renewal: { kind: 'paid', state: 'open', ends_at: null, days_left: null }, created_at: '2026-01-01T00:00:00Z' }
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue({ cards: [card], meta: { total: 1, page: 1, per_page: 24, last_page: 1 }, counts: { all: 1, health: { healthy: 0, quiet: 0, attention: 1, suspended: 0 }, renewal: { lapsed: 0, soon: 0, later: 0, open: 1 }, plans: { starter: 1 } }, plans: [] })
    renderWithProviders(<OrganizationsBoard onOpen={() => {}} />)

    expect(await screen.findByTestId('org-reasons-alpha')).toHaveTextContent('متأخرة بالدفع')
    fireEvent.click(screen.getByTestId('org-sort-priority'))
    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/super-admin/organizations/board', expect.objectContaining({ sort: 'priority' })))
  })
  it('a service reason chip shows its server count, hides the empty ones and asks for exactly that list', async () => {
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue({ cards: [], meta: { total: 0, page: 1, per_page: 24, last_page: 1 }, counts: { all: 3, health: { healthy: 3, quiet: 0, attention: 0, suspended: 0 }, renewal: { lapsed: 0, soon: 0, later: 0, open: 3 }, plans: {}, reasons: { sign_in: 2, mail_failed: 0, sync_failed: 1 } }, plans: [] })
    renderWithProviders(<OrganizationsBoard onOpen={() => {}} />)

    const chip = await screen.findByTestId('org-reason-sign_in')
    expect(chip).toHaveTextContent('2')
    expect(screen.queryByTestId('org-reason-mail_failed')).toBeNull()
    fireEvent.click(chip)
    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/super-admin/organizations/board', expect.objectContaining({ reason: 'sign_in' })))
  })
  it('a company with failed jobs offers one confirmed retry that posts to its own address, and none without', async () => {
    const base = { id: 'c1', name: 'Alpha', slug: 'alpha', system_name: null, logo_url: null, color: null, plan: { key: 'starter', name: 'Starter' }, is_active: true, status: 'active', state: 'active', health: 'attention', reasons: ['queue_failed'], priority: 76, seats: { used: 1, limit: null }, usage: { projects: { used: 1, limit: null }, leads_per_month: { used: 1, limit: null }, storage_mb: { used: 0, limit: null } }, pulse: Array(14).fill(0), leads_14d: 0, last_lead_at: null, renewal: { kind: 'paid', state: 'open', ends_at: null, days_left: null }, created_at: '2026-01-01T00:00:00Z' }
    vi.spyOn(api, 'apiGet').mockResolvedValue({ cards: [{ ...base, failed_jobs: 3 }, { ...base, id: 'c2', name: 'Beta', slug: 'beta', reasons: [], failed_jobs: null }], meta: { total: 2, page: 1, per_page: 24, last_page: 1 }, counts: { all: 2, health: { healthy: 1, quiet: 0, attention: 1, suspended: 0 }, renewal: { lapsed: 0, soon: 0, later: 0, open: 2 }, plans: { starter: 2 }, reasons: { queue_failed: 1 } }, plans: [] })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ retried: 3 })
    renderWithProviders(<OrganizationsBoard onOpen={() => {}} />)

    expect(await screen.findByTestId('org-reasons-alpha')).toHaveTextContent('وظائف فاشلة')
    expect(screen.queryByTestId('org-retry-beta')).toBeNull()
    fireEvent.click(screen.getByTestId('org-retry-alpha'))
    expect(post).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('org-retry-confirm-alpha'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/organizations/c1/retry-failed', { confirm: true }))
  })
  it('an audit row that names a company opens that company, and one without a company has no such link', async () => {
    const row = (id: number, tenant: { id: string; name: string } | null) => ({ id, action: 'tenant.updated', actor: { name: 'Owner', email: 'o@example.test' }, tenant, changes: null, ip: null, created_at: '2026-12-01T10:00:00Z' })
    vi.spyOn(api, 'apiGetPaginated').mockResolvedValue({ data: [row(1, { id: 'c1', name: 'Alpha' }), row(2, null)], meta: undefined } as never)
    renderWithProviders(<PlatformAuditList />)

    const rows = await screen.findAllByTestId('platform-audit-row')
    fireEvent.click(rows[0].querySelector('button') as HTMLElement)
    expect(await screen.findByTestId('audit-open-company')).toHaveAttribute('href', '/platform/companies/c1')
    fireEvent.click(screen.getAllByRole('button', { name: /close|إغلاق/i })[0])
    fireEvent.click(rows[1].querySelector('button') as HTMLElement)
    await waitFor(() => expect(screen.queryByTestId('audit-open-company')).toBeNull())
  })
})
