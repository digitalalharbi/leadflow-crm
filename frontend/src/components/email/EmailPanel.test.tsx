import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { EmailPanel } from './EmailPanel'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import type { Lead, LeadMessage } from '@/types/api'

const lead = { id: 'l1', email: 'nouf@customer.example', email_opt_out_at: null, email_bounced_at: null, project: null } as unknown as Lead

const message = (over: Partial<LeadMessage>): LeadMessage => ({
  id: 'm1', direction: 'outbound', channel: 'email', message_type: 'text', template_name: null, subject: 'عرض', body: 'مرحبًا',
  status: 'sent', sent_at: null, delivered_at: null, read_at: null, failed_at: null, failure_code: null, failure_reason: null,
  delivery: 'sent', via: 'sales@example.test', created_at: '2026-12-23T10:00:00Z', ...over,
})

function route(messages: LeadMessage[], mailboxes: object) {
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
    if (url === '/email/mailboxes') return mailboxes as never
    if (url === '/email/capability') return { can_send: true, mode: 'gmail', replies_tracked: true } as never
    if (url.startsWith('/message-templates')) return { templates: [], variables: [] } as never
    if (url.includes('/messages')) return { data: messages, meta: { current_page: 1, last_page: 1, per_page: 30, total: messages.length } } as never
    return {} as never
  })
  vi.spyOn(api, 'apiGetPaginated').mockResolvedValue({ data: messages, meta: { current_page: 1, last_page: 1, per_page: 30, total: messages.length } } as never)
}

const MAILBOXES = {
  mailboxes: [
    { id: 'w1', provider: 'gmail', address: 'sales@example.test', kind: 'workspace', default: false },
    { id: 'p1', provider: 'outlook', address: 'rep@example.test', kind: 'personal', default: true },
  ],
  can_connect: [],
  mine: [],
}

describe('the email panel', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('draws where each email stands, a bounce stopped in red with its reason, and which mailbox it went through', async () => {
    route([
      message({ id: 'a', delivery: 'opened', status: 'read', read_at: '2026-12-23T11:00:00Z' }),
      message({ id: 'b', delivery: 'bounced', status: 'failed', failure_code: 'bounced', failure_reason: 'العنوان غير موجود' }),
      message({ id: 'c', direction: 'inbound', delivery: 'received', status: 'received', via: 'sales@example.test' }),
    ], MAILBOXES)
    renderWithProviders(<EmailPanel lead={lead} />)

    const tracks = await screen.findAllByTestId('email-delivery')
    // The customer's reply has no delivery line: it is theirs, not ours.
    expect(tracks.map((t) => t.getAttribute('data-delivery'))).toEqual(['bounced', 'opened'])
    expect(screen.getByText('العنوان غير موجود')).toBeInTheDocument()
    expect(screen.getAllByTestId('email-via')[0]).toHaveTextContent('sales@example.test')
  })

  it('offers the mailboxes to send from, starts on the default, and sends through the one picked', async () => {
    route([], MAILBOXES)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ message: message({}) })
    renderWithProviders(<EmailPanel lead={lead} />)

    const rep = await screen.findByTestId('email-mailbox-p1')
    expect(rep).toHaveAttribute('aria-checked', 'true')
    fireEvent.click(screen.getByTestId('email-mailbox-w1'))
    expect(screen.getByTestId('email-mailbox-w1')).toHaveAttribute('aria-checked', 'true')

    fireEvent.change(screen.getByTestId('email-subject'), { target: { value: 'موضوع' } })
    fireEvent.change(screen.getByTestId('email-body'), { target: { value: 'نص' } })
    fireEvent.click(screen.getByTestId('send-email'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/leads/l1/emails', expect.objectContaining({ mailbox: 'w1' })))
  })

  it('offers connecting their own mailbox to a person who has none, never a password field', async () => {
    route([], { mailboxes: [MAILBOXES.mailboxes[0]], can_connect: ['gmail', 'outlook'], mine: [] })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ url: 'https://accounts.example.test/consent' })
    const assign = vi.fn()
    Object.defineProperty(window, 'location', { value: { ...window.location, assign }, writable: true })
    renderWithProviders(<EmailPanel lead={lead} />)

    fireEvent.click(await screen.findByTestId('email-connect-mine-gmail'))

    await waitFor(() => expect(assign).toHaveBeenCalledWith('https://accounts.example.test/consent'))
    expect(post).toHaveBeenCalledWith('/email/mailboxes/gmail/authorize')
    expect(screen.queryByLabelText(/password|كلمة المرور/i)).toBeNull()
  })
})
