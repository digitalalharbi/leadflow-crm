import { beforeAll, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { DeliveryBoard } from './DeliveryBoard'
import { SenderHealth } from './SenderHealth'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

const sender = vi.hoisted(() => ({ value: { state: 'unreachable', reason: 'resolver', provider: 'smtp', address: 'a@x.test', domain: 'x.test', records: null } as Record<string, unknown> }))

vi.mock('@/features/messaging', async (original) => ({
  ...(await original<typeof import('@/features/messaging')>()),
  fetchSenderDomain: vi.fn(() => Promise.resolve(sender.value)),
  sendTestToMyself: vi.fn(() => Promise.resolve({ sent_to: 'me@x.test', from: 'a@x.test', simulated: false })),
  fetchDelivery: vi.fn(() => Promise.resolve({
    days: 7, reply_days: 7, templates: [],
    channels: {
      whatsapp: { total: 4, sent: 4, delivered: 3, read: 2, replied: 1, failed: 1, bounced: null, opted_out: 0, pending: 0, simulated: 0, signals: { delivered: true, read: true }, failures: [{ group: 'window_closed', kind: 'delivery', actor: 'admin', count: 1, last_at: null }] },
      email: { total: 3, sent: 3, delivered: null, read: 0, replied: null, replies_measurable: false, replies_blocker: 'no_inbound_address', failed: 0, bounced: 0, opted_out: 0, pending: 0, simulated: 0, signals: { delivered: false, read: true }, failures: [] },
    },
  })),
  fetchAffectedLeads: vi.fn(() => Promise.resolve({ leads: [{ id: 'lead-1', name: 'عميل تجريبي', at: null, reason: null }] })),
}))

beforeAll(async () => { await i18n.changeLanguage('ar') })

const wrap = (ui: React.ReactNode) => render(<MemoryRouter><QueryClientProvider client={new QueryClient()}>{ui}</QueryClientProvider></MemoryRouter>)

describe('sender domain card', () => {
  it('shows dashes, not red marks, when DNS could not be read', async () => {
    wrap(<SenderHealth />)

    expect(await screen.findByTestId('sender-unread')).toBeInTheDocument()
    for (const name of ['spf', 'dkim', 'dmarc']) expect(screen.getByTestId(`record-${name}`)).toHaveAttribute('data-state', 'none')
  })

  it('marks a missing record red and a published one green', async () => {
    sender.value = { state: 'partial', reason: null, provider: 'smtp', address: 'a@x.test', domain: 'x.test', records: { spf: 'ok', dkim: 'missing', dmarc: 'unknown' } }
    wrap(<SenderHealth />)

    await waitFor(() => expect(screen.getByTestId('record-spf')).toHaveAttribute('data-state', 'ok'))
    expect(screen.getByTestId('record-dkim')).toHaveAttribute('data-state', 'missing')
    expect(screen.getByTestId('record-dmarc')).toHaveAttribute('data-state', 'unknown')
  })
})

describe('delivery board leads one tap away', () => {
  it('shows the numbers but offers no names to a person who may not see leads', async () => {
    useAuth.setState({ user: { id: 'u', role: 'marketing_manager', permissions: ['automation.view'] } as unknown as User })
    wrap(<DeliveryBoard />)

    expect(await screen.findByTestId('open-whatsapp-window_closed')).toBeDisabled()
  })

  it('shows a dash for a signal a channel never gives and opens the affected leads from a reason', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'automation.view'] } as unknown as User })
    wrap(<DeliveryBoard />)

    expect(await screen.findByTestId('delivery-whatsapp')).toHaveTextContent('—')
    await userEvent.click(await screen.findByTestId('open-whatsapp-window_closed'))

    const lead = await screen.findByTestId('affected-lead')
    expect(lead).toHaveTextContent('عميل تجريبي')
    expect(lead).toHaveAttribute('href', '/leads/lead-1')
  })

  it('says why a reply figure is a dash instead of showing a zero, and keeps the real number where it is measured', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'automation.view'] } as unknown as User })
    wrap(<DeliveryBoard />)

    const email = await screen.findByTestId('delivery-email')
    const row = Array.from(email.querySelectorAll('li')).find((li) => li.textContent?.includes(i18n.t('messaging.metric.replied')))
    expect(row).toHaveTextContent('—')
    expect(row).toHaveAttribute('title', i18n.t('messaging.repliesBlocker.no_inbound_address'))
    const wa = Array.from(screen.getByTestId('delivery-whatsapp').querySelectorAll('li')).find((li) => li.textContent?.includes(i18n.t('messaging.metric.replied')))
    expect(wa).toHaveTextContent('1')
  })
})
