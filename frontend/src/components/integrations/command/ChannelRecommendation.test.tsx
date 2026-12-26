import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { HubChannel } from '@/features/integrationHub'
import { ChannelRecommendation } from './ChannelRecommendation'

const get = vi.fn()
const post = vi.fn()

vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiGet: (...a: unknown[]) => get(...a), apiPost: (...a: unknown[]) => post(...a) }))
const who = vi.hoisted(() => ({ user: { role: 'admin' } as { role: string; permissions?: string[] } }))
vi.mock('@/stores/auth', () => ({ useAuth: (sel: (s: { user: typeof who.user }) => unknown) => sel({ user: who.user }) }))

const channel = (over: Partial<HubChannel> = {}) => ({ key: 'meta', recommended: { signal_kind: 'recommendation', signal_ref: 'meta', action: 'reconnect_channel', reason: 'grant_refused', owner_role: 'admin', sensitive: true }, ...over }) as HubChannel
const action = (status: string) => ({ id: 'a1', signal_kind: 'recommendation', signal_ref: 'meta', reason: 'x', action: 'reconnect_channel', sensitive: true, owner_role: 'admin', owner_user_id: null, status, metric: null, baseline: null, after: null, measured_at: null, created_at: null })

describe('ChannelRecommendation', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); get.mockReset(); post.mockReset(); who.user = { role: 'admin' } })

  it('proposes then approves the recommended step, marks a refused connection as sensitive, and sends no metric', async () => {
    get.mockResolvedValue({ actions: [] })
    post.mockImplementation((url: string) => Promise.resolve({ action: action(url.endsWith('/approve') ? 'approved' : 'proposed') }))
    renderWithProviders(<ChannelRecommendation channel={channel()} />)

    expect(screen.getByTestId('rec-action')).toHaveTextContent('أعد الربط')
    expect(screen.getByTestId('rec-sensitive')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('rec-approve'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/recommended-actions/a1/approve'))
    expect(post).toHaveBeenCalledWith('/recommended-actions', expect.objectContaining({ signal_kind: 'recommendation', signal_ref: 'meta', action: 'reconnect_channel' }))
    expect(post.mock.calls[0][1]).not.toHaveProperty('metric')
  })

  it('reuses a proposal already on record and shows an approved one as approved', async () => {
    get.mockResolvedValue({ actions: [action('approved')] })
    renderWithProviders(<ChannelRecommendation channel={channel()} />)

    expect(await screen.findByTestId('rec-approved')).toBeInTheDocument()
    expect(screen.queryByTestId('rec-approve')).toBeNull()
  })

  it('says nothing for a channel with nothing recommended', () => {
    renderWithProviders(<ChannelRecommendation channel={channel({ recommended: null })} />)

    expect(screen.queryByTestId('channel-recommendation')).toBeNull()
  })

  it('shows no button to a role that may only view integrations, and no list is fetched for them', async () => {
    who.user = { role: 'marketing_manager', permissions: ['integrations.view', 'campaigns.view'] }
    renderWithProviders(<ChannelRecommendation channel={channel()} />)

    expect(screen.queryByTestId('channel-recommendation')).not.toBeInTheDocument()
    expect(get).not.toHaveBeenCalled()
  })
})
