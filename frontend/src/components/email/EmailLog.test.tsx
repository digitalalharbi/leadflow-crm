import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { EmailLog } from './EmailLog'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: (...a: unknown[]) => get(...a), apiDelete: vi.fn() }))

const msg = (id: string, extra = {}) => ({ id, lead_id: null, lead_name: 'عميل', to: 'a@customer.test', subject: 'موضوع', template_name: null, status: 'sent', failure_reason: null, scheduled_for: null, sent_at: '2026-12-01T10:00:00Z', read_at: null, created_at: '2026-12-01T09:00:00Z', ...extra })
const mount = () => render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><EmailLog /></MemoryRouter></QueryClientProvider>)

describe('email log', () => {
  it('shows what became of each email and the status chips carry their counts; choosing one asks the server for it', async () => {
    get.mockResolvedValue({ messages: [msg('1'), msg('2', { status: 'failed', failure_reason: 'رُفض العنوان' })], counts: { pending: 0, sent: 1, read: 0, failed: 1 }, page: 1, last_page: 1 })
    mount()
    expect(await screen.findByTestId('row-1')).toBeTruthy()
    expect(screen.getByTestId('row-2')).toBeTruthy()
    expect(screen.getByText('رُفض العنوان')).toBeTruthy()
    expect(screen.getByTestId('email-log-failed')).toHaveTextContent('1')
    await userEvent.click(screen.getByTestId('email-log-failed'))
    await waitFor(() => expect(get).toHaveBeenCalledWith('/email-messages', expect.objectContaining({ status: 'failed' })))
  })

  it('an old row with no subject, name or address shows dashes, and a long subject is clipped with the full text on hover', async () => {
    const long = 'موضوع قديم طويل جدًا '.repeat(15)
    get.mockResolvedValue({ messages: [msg('1', { subject: null, lead_name: null, to: null }), msg('2', { subject: long })], counts: undefined, page: 1, last_page: 1 })
    mount()
    expect(await screen.findByTestId('row-1')).toHaveTextContent('—')
    expect(screen.getByText(long.trim())).toHaveAttribute('title', long)
    // Counts that did not arrive are a dash, never a zero.
    expect(screen.getByTestId('email-log-failed')).toHaveTextContent('—')
    expect(screen.getByTestId('email-log-failed')).not.toHaveTextContent('0')
  })
})
