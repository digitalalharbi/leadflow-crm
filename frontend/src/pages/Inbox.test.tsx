import i18n from '@/i18n'
import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { InboxPage } from './Inbox'

const post = vi.fn().mockResolvedValue({ done: 1, skipped: [] })
const { CHANNELS, TIMELINE, CENTRE } = vi.hoisted(() => ({
  CENTRE: {
    attention: 3,
    cards: [
      { key: 'waiting', channel: 'all', tone: 'attention', count: 3, happened: { code: 'customers_wait', n: 3, minutes: 90 }, required: { code: 'reply', actor: 'rep' }, to: '/inbox?show=awaiting' },
      { key: 'approvals', channel: 'all', tone: 'attention', count: 2, happened: { code: 'drafts_wait', n: 2 }, required: { code: 'approve', actor: 'admin' }, to: '/inbox?tab=approvals' },
      { key: 'whatsapp', channel: 'whatsapp', tone: 'blocked', count: null, happened: { code: 'state_awaiting_credentials', n: null }, required: { code: 'connect', actor: 'admin' }, to: '/integrations', state: 'awaiting_credentials' },
      { key: 'email', channel: 'email', tone: 'attention', count: null, happened: { code: 'state_sandbox', n: null }, required: { code: 'connect_real', actor: 'admin' }, to: '/integrations', state: 'sandbox', replies_tracked: false },
      { key: 'failed', channel: 'all', tone: 'ok', count: 0, happened: { code: 'clear', n: 0 }, required: null, to: '/inbox?tab=delivery' },
    ],
  },
  CHANNELS: {
    whatsapp: {
      provider: 'whatsapp_cloud', label: 'Meta Cloud API', official: true, state: 'awaiting_credentials', can_send: false, templates: { active: 2, approved: 1 }, catalogue: [],
      capabilities: { text: 'yes', template: 'yes', document: 'yes', inbound_webhook: 'yes', delivery_receipts: 'yes', referral_attribution: 'conditional' },
    },
    email: { provider: 'mock', state: 'sandbox', can_send: true, replies_tracked: false },
    rules: { whatsapp_window_hours: 24, template_only_outside_window: true, opt_out_respected: true, per_lead_per_minute: 10, quiet_hours: { enabled: true, start: '21:00', end: '08:00' } },
    approvals: { waiting: 2 },
  },
  TIMELINE: {
    items: [
      { type: 'message', at: '2026-12-01T13:00:00Z', message: { id: 'm2', direction: 'inbound', channel: 'whatsapp', message_type: 'text', template_name: null, body: 'ردّ العميل', status: 'received', sent_at: null, delivered_at: null, read_at: null, failed_at: null, failure_code: null, failure_reason: null, created_at: '2026-12-01T13:00:00Z' } },
      { type: 'note', at: '2026-12-01T12:00:00Z', note: { id: 'n1', body: 'ملاحظة الفريق', user: { id: 'u1', name: 'عضو' }, created_at: '2026-12-01T12:00:00Z' } },
    ],
    counts: { all: 2, whatsapp: 1, email: 0, note: 1 },
    kind: 'all',
    meta: { page: 1, per_page: 30, total: 2, has_more: false },
  },
}))
vi.mock('@/lib/api', () => ({
  apiGet: vi.fn((path: string) => Promise.resolve(
    path === '/communications/channels' ? CHANNELS
      : path === '/communications/centre' ? CENTRE
      : path.endsWith('/timeline') ? TIMELINE
        : { show: { all: 9, awaiting: 3, late: 1, unread: 2 }, where: { open: 9, snoozed: 1, closed: 0 }, channel: { all: 9, whatsapp: 7, email: 2 }, who: { all: 9, mine: 4, unassigned: 5 } },
  )),
  apiPost: (...args: unknown[]) => post(...args),
  apiGetPaginated: vi.fn().mockResolvedValue({
    data: [{ lead: { id: 'l1', full_name: 'عميل' }, owner: null, owner_id: null, stage: 'new', unread: true, snoozed_until: null, closed: false, channel: 'whatsapp', direction: 'inbound', awaiting_reply: true, qualification: null, sla: { state: 'breached', target_minutes: 30, deadline: '2020-01-01T00:00:00Z', minutes_left: -90 }, next_action: { action: 'call_now', urgency: 'critical', reason: 'ينتظر من ٩٠ دقيقة' }, preview: 'هلا', at: null }],
    meta: undefined,
  }),
}))
vi.mock('@/features/leads', () => ({ fetchLead: vi.fn().mockResolvedValue({ lead: { id: 'l1' } }), fetchAssignableUsers: vi.fn().mockResolvedValue([]), assignLead: vi.fn(), projectListQuery: { queryKey: ['projects', 'list'], queryFn: () => Promise.resolve([]) } }))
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
    // The next step and why, from the server's own rule engine.
    expect(screen.getByTestId('next-action')).toHaveAttribute('data-urgency', 'critical')
    expect(screen.getByTestId('next-action')).toHaveAttribute('title', 'ينتظر من ٩٠ دقيقة')
    // The centre asks in cards: a channel without credentials is blocked and says what is required; a clear card is a chip, not a card.
    expect(await screen.findByTestId('centre-card-whatsapp')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('centre-happened-whatsapp')).toHaveTextContent('بانتظار بيانات الاعتماد')
    expect(screen.getByTestId('centre-required-whatsapp')).toHaveTextContent('اربط القناة')
    expect(screen.getByTestId('centre-card-email')).toHaveAttribute('data-tone', 'warn')
    expect(screen.getByTestId('centre-count-approvals')).toHaveTextContent('2')
    expect(screen.getByTestId('centre-open-waiting')).toHaveAttribute('href', '/inbox?show=awaiting')
    expect(screen.queryByTestId('centre-card-failed')).toBeNull()
    expect(screen.getByTestId('centre-fine')).toHaveTextContent(i18n.t('centre.card.failed'))
    expect(screen.getByTestId('rule-window')).toBeTruthy()
    await userEvent.click(screen.getByTestId('inbox-item'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/inbox/l1/state', { action: 'read' }))
    // The drawer holds the person's whole timeline: the customer's message and the team's note, each chip with its count.
    expect(await screen.findByTestId('timeline-note')).toHaveTextContent('ملاحظة الفريق')
    expect(screen.getByTestId('thread-inbound')).toHaveTextContent('ردّ العميل')
    expect(screen.getByTestId('timeline-kind-note')).toHaveTextContent('1')
    expect(screen.getByTestId('timeline-kind-all')).toHaveTextContent('2')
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
