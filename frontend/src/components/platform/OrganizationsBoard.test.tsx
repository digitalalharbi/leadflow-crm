import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { OrganizationsBoard, type OrgCard } from './OrganizationsBoard'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const pulse = (n: number) => [...Array(13).fill(0), n]

const card = (over: Partial<OrgCard> & { slug: string }): OrgCard => ({
  id: `id-${over.slug}`, name: `Org ${over.slug}`, system_name: null, color: null,
  plan: { key: 'growth', name: 'Growth' }, is_active: true, health: 'healthy',
  seats: { used: 3, limit: 5 },
  usage: { projects: { used: 1, limit: 3 }, leads_per_month: { used: 40, limit: null }, storage_mb: { used: 0, limit: 500 } },
  pulse: pulse(4), leads_14d: 4, last_lead_at: new Date().toISOString(),
  renewal: { kind: 'paid', state: 'later', ends_at: new Date(Date.now() + 20 * 86_400_000).toISOString(), days_left: 20 },
  created_at: new Date().toISOString(),
  ...over,
})

const board = (cards: OrgCard[]) => ({
  cards,
  meta: { total: cards.length, page: 1, per_page: 24, last_page: 1 },
  counts: {
    all: cards.length,
    health: { healthy: 1, quiet: 0, attention: 0, suspended: 1 },
    renewal: { lapsed: 0, soon: 0, later: 1, open: 1 },
    plans: { growth: 2 },
  },
  plans: [{ key: 'growth', name: 'Growth', price_monthly: '99.00', currency: 'SAR', included_seats: 5, is_active: true }],
})

describe('the organizations board', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
    Element.prototype.scrollTo = vi.fn()
  })
  beforeEach(() => vi.restoreAllMocks())

  it('draws one card per company with seats, plan, health and a dash where no date is set', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board([
      card({ slug: 'alpha' }),
      card({ slug: 'beta', is_active: false, health: 'suspended', renewal: { kind: 'paid', state: 'open', ends_at: null, days_left: null } }),
    ]))
    renderWithProviders(<OrganizationsBoard onOpen={vi.fn()} />)

    const alpha = await screen.findByTestId('tenant-row-alpha')
    expect(alpha).toHaveTextContent('3/5')
    expect(alpha).toHaveAttribute('data-health', 'healthy')
    expect(screen.getByTestId('tenant-row-beta').querySelector('[data-testid="org-renewal-chip"]')).toHaveTextContent('—')
    expect(screen.getByTestId('org-count')).toHaveTextContent('2')
  })

  it('suspends only after a second press and resumes in one', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board([card({ slug: 'alpha' }), card({ slug: 'beta', is_active: false, health: 'suspended' })]))
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<OrganizationsBoard onOpen={vi.fn()} />)

    fireEvent.click(await screen.findByTestId('org-suspend-alpha'))
    expect(patch).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('org-suspend-confirm-alpha'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/tenants/id-alpha', { is_active: false }))

    fireEvent.click(screen.getByTestId('org-resume-beta'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/tenants/id-beta', { is_active: true }))
  })

  it('asks the server for the chosen plan and health, and a press on a card opens it', async () => {
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue(board([card({ slug: 'alpha' })]))
    const onOpen = vi.fn()
    renderWithProviders(<OrganizationsBoard onOpen={onOpen} />)

    fireEvent.click(await screen.findByTestId('org-plan-growth'))
    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/super-admin/organizations/board', expect.objectContaining({ plan: 'growth' })))
    fireEvent.click(screen.getByTestId('org-health-suspended'))
    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/super-admin/organizations/board', expect.objectContaining({ plan: 'growth', health: 'suspended' })))

    fireEvent.click(screen.getByTestId('tenant-row-alpha'))
    expect(onOpen).toHaveBeenCalledWith(expect.objectContaining({ id: 'id-alpha', slug: 'alpha' }))
  })
})
