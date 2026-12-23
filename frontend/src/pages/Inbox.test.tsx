import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { InboxPage } from './Inbox'

const post = vi.fn().mockResolvedValue({ done: 1, skipped: [] })
vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockResolvedValue({ unread: 2, awaiting: 3, snoozed: 1, closed: 0 }),
  apiPost: (...args: unknown[]) => post(...args),
  apiGetPaginated: vi.fn().mockResolvedValue({
    data: [{ lead: { id: 'l1', full_name: 'عميل' }, owner: null, owner_id: null, stage: 'new', unread: true, snoozed_until: null, closed: false, channel: 'whatsapp', direction: 'inbound', awaiting_reply: true, preview: 'هلا', at: null }],
    meta: undefined,
  }),
}))
vi.mock('@/features/leads', () => ({ fetchLead: vi.fn().mockResolvedValue({ lead: { id: 'l1' } }), fetchAssignableUsers: vi.fn().mockResolvedValue([]), assignLead: vi.fn() }))
vi.mock('@/components/email/LeadMessaging', () => ({ LeadMessaging: () => <div /> }))

describe('Inbox', () => {
  it('shows unread with counts, and opening a conversation marks it read', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter><InboxPage /></MemoryRouter>
      </QueryClientProvider>,
    )
    expect(await screen.findByTestId('inbox-unread-dot')).toBeTruthy()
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
