import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { InboxPage } from './Inbox'

const post = vi.fn().mockResolvedValue({ done: 1, skipped: [] })
vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockResolvedValue({ show: { all: 9, awaiting: 3, unread: 2 }, where: { open: 9, snoozed: 1, closed: 0 }, channel: { all: 9, whatsapp: 7, email: 2 }, who: { all: 9, mine: 4, unassigned: 5 } }),
  apiPost: (...args: unknown[]) => post(...args),
  apiGetPaginated: vi.fn().mockResolvedValue({
    data: [{ lead: { id: 'l1', full_name: 'عميل' }, owner: null, owner_id: null, stage: 'new', unread: true, snoozed_until: null, closed: false, channel: 'whatsapp', direction: 'inbound', awaiting_reply: true, qualification: null, sla: { state: 'breached', target_minutes: 30, deadline: '2020-01-01T00:00:00Z', minutes_left: -90 }, preview: 'هلا', at: null }],
    meta: undefined,
  }),
}))
vi.mock('@/features/leads', () => ({ fetchLead: vi.fn().mockResolvedValue({ lead: { id: 'l1' } }), fetchAssignableUsers: vi.fn().mockResolvedValue([]), assignLead: vi.fn() }))
vi.mock('@/features/conversations', () => ({
  fetchLeadMessages: vi.fn().mockResolvedValue({ data: [], meta: undefined }),
  fetchMessageTemplates: vi.fn().mockResolvedValue({ templates: [], variables: [] }),
  fetchWhatsappCapability: vi.fn().mockResolvedValue({ can_send: true, mode: 'mock' }),
  sendLeadMessage: vi.fn(),
}))
vi.mock('@/features/email', () => ({ sendLeadEmail: vi.fn() }))
vi.mock('@/components/ai/DraftReplyButton', () => ({ DraftReplyButton: () => null }))

describe('Inbox', () => {
  it('shows unread with counts, and opening a conversation marks it read', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><InboxPage /></MemoryRouter>
      </QueryClientProvider>,
    )
    expect(await screen.findByTestId('inbox-unread-dot')).toBeTruthy()
    // Each chip carries the number of the list it opens; the card carries its answer clock.
    expect(await screen.findByTestId('inbox-show-awaiting')).toHaveTextContent('3')
    expect(screen.getByTestId('inbox-channel-email')).toHaveTextContent('2')
    expect(screen.getByTestId('inbox-who-unassigned')).toHaveTextContent('5')
    expect(screen.getByTestId('inbox-sla')).toHaveAttribute('data-state', 'breached')
    await userEvent.click(screen.getByTestId('inbox-item'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/inbox/l1/state', { action: 'read' }))
    await userEvent.click(await screen.findByTestId('inbox-close'))
    expect(post).toHaveBeenCalledWith('/inbox/l1/state', { action: 'close' })
  })

  it('ticks conversations and applies one action to all of them through the bulk endpoint', async () => {
    post.mockClear()
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><InboxPage /></MemoryRouter>
      </QueryClientProvider>,
    )
    expect(screen.queryByTestId('inbox-bulk-bar')).toBeNull()

    await userEvent.click(await screen.findByTestId('inbox-select'))
    expect(screen.getByTestId('inbox-bulk-count')).toHaveTextContent('1')
    // Assigning is for those who may hand work on; this person may not, so the chip is not offered.
    expect(screen.queryByTestId('inbox-bulk-assign')).toBeNull()

    await userEvent.click(screen.getByTestId('inbox-bulk-read'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/inbox/bulk', { action: 'read', ids: ['l1'] }))
    await waitFor(() => expect(screen.queryByTestId('inbox-bulk-bar')).toBeNull())

    await userEvent.click(screen.getByTestId('inbox-select-all'))
    await userEvent.click(screen.getByTestId('inbox-bulk-snooze'))
    await userEvent.click(screen.getByTestId('inbox-bulk-until-tomorrow'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/inbox/bulk', expect.objectContaining({ action: 'snooze', ids: ['l1'], until: expect.any(String) })))
  })
})
