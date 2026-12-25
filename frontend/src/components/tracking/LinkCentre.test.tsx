import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { renderWithProviders } from '@/test/utils'
import { CampaignBoard } from './CampaignBoard'
import { ApprovedHostsPanel } from './ApprovedHostsPanel'
import { LinkRevisionsPanel } from './LinkRevisionsPanel'
import type { TrackingLink } from '@/features/tracking'

const approve = vi.fn()
const remove = vi.fn()

vi.mock('@/features/tracking', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/tracking')>()),
  fetchApprovedHosts: () => Promise.resolve({ hosts: [{ id: 7, host: 'nargis.example', created_at: '' }] }),
  approveHost: (...a: unknown[]) => approve(...a),
  removeApprovedHost: (...a: unknown[]) => remove(...a),
  fetchRevisions: () => Promise.resolve({
    revision: 2,
    revisions: [
      { id: 2, revision: 2, action: 'destination_changed', at: new Date().toISOString(), by: 'مدير', reason: 'صفحة جديدة', changes: { before: { destination_url: 'https://a.example/old' }, after: { destination_url: 'https://a.example/new' }, affects_attribution: [] } },
      { id: 1, revision: 1, action: 'created', at: new Date().toISOString(), by: 'مدير', reason: null, changes: {} },
    ],
  }),
}))

const link = (id: string, clicks: number, leads: number): TrackingLink => ({
  id, token: `tok${id}`, url: `https://mohtam.test/t/tok${id}`, name: `رابط ${id}`, kind: 'link', channel: 'snapchat', landing_page: null, branch: null, destination_url: null, utm: {},
  is_active: true, is_live: true, expires_at: null, destination_type: 'web', link_source: { kind: 'declared', campaign: 'رمضان' },
  stats: { clicks, visitors: clicks, visits: 0, forms: 0, whatsapp_clicks: 0, call_clicks: 0, leads, qualified: 0, won: 0, revenue: 0, conversion: null, last_event_at: null, devices: { mobile: clicks, desktop: 0, tablet: 0, unknown: 0 } },
})

describe('the campaign board', () => {
  it('groups links under their campaign and marks only the one that is ahead', () => {
    const a = link('a', 40, 6)
    const b = link('b', 30, 1)
    renderWithProviders(
      <CampaignBoard rows={[{ campaign: { id: 'c1', name: 'رمضان' }, links: 2, live: 2, clicks: 70, leads: 7, conversion: 10, ahead: 'a', link_ids: ['a', 'b'] }, { campaign: null, links: 0, live: 0, clicks: 0, leads: 0, conversion: null, ahead: null, link_ids: [] }]}
        links={[a, b]} canEdit actionsFor={() => ({ onCopy: vi.fn(), onQr: vi.fn(), onAnalytics: vi.fn(), onEdit: vi.fn(), onTest: vi.fn(), onToggle: vi.fn() })} />,
    )

    expect(screen.getByTestId('campaign-c1')).toHaveTextContent('رمضان')
    expect(screen.getByTestId('ahead-toka')).toBeInTheDocument()
    expect(screen.queryByTestId('ahead-tokb')).toBeNull()
    expect(screen.getByTestId('campaign-none')).toHaveTextContent('—')
    // What the marketer declared is shown as a declaration, never as a verified source.
    expect(screen.getByTestId('declared-toka')).toBeInTheDocument()
    expect(screen.queryByTestId('matched-toka')).toBeNull()
  })
})

describe('the approved hosts', () => {
  it('lists them, adds one and removes one', async () => {
    approve.mockResolvedValue({ host: { id: 8, host: 'shop.example', created_at: '' } })
    remove.mockResolvedValue(undefined)
    const user = userEvent.setup()
    renderWithProviders(<ApprovedHostsPanel canEdit />)

    expect(await screen.findByTestId('host-nargis.example')).toBeInTheDocument()
    await user.type(screen.getByTestId('host-input'), 'shop.example')
    await user.click(screen.getByTestId('host-add'))
    await waitFor(() => expect(approve).toHaveBeenCalledWith('shop.example'))

    await user.click(screen.getByTestId('host-remove-nargis.example'))
    await waitFor(() => expect(remove).toHaveBeenCalledWith(7))
  })

  it('a person who cannot edit sees them and no way to change them', async () => {
    renderWithProviders(<ApprovedHostsPanel canEdit={false} />)

    expect(await screen.findByTestId('host-nargis.example')).toBeInTheDocument()
    expect(screen.queryByTestId('host-input')).toBeNull()
  })
})

describe('the edit log', () => {
  it('shows each change with what it was and what it became', async () => {
    renderWithProviders(<LinkRevisionsPanel linkId="l1" />)

    const row = await screen.findByTestId('revision-2')
    expect(row).toHaveTextContent('https://a.example/old')
    expect(row).toHaveTextContent('https://a.example/new')
    expect(row).toHaveTextContent('صفحة جديدة')
    expect(screen.getByTestId('revision-1')).toBeInTheDocument()
  })
})
