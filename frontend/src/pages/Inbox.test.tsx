import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { InboxPage } from './Inbox'

const post = vi.fn().mockResolvedValue({})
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
})
