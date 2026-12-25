import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ContactTimeline } from './ContactTimeline'
import { notificationTarget } from '@/features/notifications'
import type { AppNotification } from '@/types/api'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: (...a: unknown[]) => get(...a), apiPost: (...a: unknown[]) => post(...a) }))

const message = (id: string, channel: 'whatsapp' | 'email', direction: 'inbound' | 'outbound', body: string, extra = {}) => ({
  type: 'message' as const, at: '2026-12-01T10:00:00Z',
  message: { id, direction, channel, message_type: 'text', template_name: null, body, status: direction === 'inbound' ? 'received' : 'sent', sent_at: null, delivered_at: null, read_at: null, failed_at: null, failure_code: null, failure_reason: null, created_at: '2026-12-01T10:00:00Z', ...extra },
})

function page(kind: string) {
  const all = [message('m1', 'whatsapp', 'outbound', 'واتساب'), message('m2', 'email', 'inbound', 'بريد'), { type: 'note' as const, at: '2026-12-01T11:00:00Z', note: { id: 'n1', body: 'ملاحظة', user: null, created_at: '2026-12-01T11:00:00Z' } }]
  const act = { type: 'action' as const, at: '2026-12-01T12:00:00Z', activity: { id: 'a1', type: 'status_changed', description: 'انتقل إلى تواصل', meta: null, user: null, created_at: '2026-12-01T12:00:00Z' } }
  const every = [...all, act]
  const items = kind === 'all' ? every : every.filter((i) => (i.type === 'note' ? kind === 'note' : i.type === 'action' ? kind === 'action' : i.message.channel === kind))
  return { items, counts: { all: 4, whatsapp: 1, email: 1, note: 1, action: 1 }, kind, meta: { page: 1, per_page: 30, total: items.length, has_more: false } }
}

function mount() {
  get.mockImplementation((_path: string, params: { kind: string }) => Promise.resolve(page(params.kind)))
  return render(<QueryClientProvider client={new QueryClient()}><ContactTimeline leadId="L1" /></QueryClientProvider>)
}

describe('ContactTimeline', () => {
  it('draws the three kinds in one list and each chip shows the size of the list it opens', async () => {
    mount()
    expect(await screen.findByTestId('timeline-note')).toHaveTextContent('ملاحظة')
    expect(screen.getAllByTestId(/^thread-(in|out)bound$/)).toHaveLength(2)
    expect(screen.getByTestId('timeline-kind-whatsapp')).toHaveTextContent('1')

    await userEvent.click(screen.getByTestId('timeline-kind-email'))
    await waitFor(() => expect(get).toHaveBeenCalledWith('/leads/L1/timeline', expect.objectContaining({ kind: 'email' })))
    await waitFor(() => expect(screen.queryByTestId('timeline-note')).toBeNull())
    expect(screen.getAllByTestId(/^thread-(in|out)bound$/)).toHaveLength(1)
  })

  it('shows what the team did as a quiet line and the actions chip opens exactly those', async () => {
    mount()
    expect(await screen.findByTestId('timeline-action')).toHaveTextContent('انتقل إلى تواصل')
    expect(screen.getByTestId('timeline-kind-action')).toHaveTextContent('1')
    await userEvent.click(screen.getByTestId('timeline-kind-action'))
    await waitFor(() => expect(screen.queryByTestId('timeline-note')).toBeNull())
    expect(screen.getAllByTestId('timeline-action')).toHaveLength(1)
  })

  it('saves an internal note and refreshes the timeline', async () => {
    post.mockResolvedValue({ note: { id: 'n2' } })
    mount()
    await screen.findByTestId('timeline-note')
    get.mockClear()
    expect(screen.getByTestId('timeline-note-save')).toBeDisabled()
    await userEvent.type(screen.getByTestId('timeline-note-input'), 'اتصلت ولم يرد')
    await userEvent.click(screen.getByTestId('timeline-note-save'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/leads/L1/notes', { body: 'اتصلت ولم يرد' }))
    await waitFor(() => expect(get).toHaveBeenCalled())
  })
})

describe('notificationTarget', () => {
  const n = (data: Record<string, unknown>) => ({ id: 'x', type: 'important', data, read_at: null, created_at: '', category: null }) as unknown as AppNotification

  it('opens the exact conversation a reply is about, never a different page than the lead', () => {
    expect(notificationTarget(n({ lead_id: 'L1', link: '/leads/L1?view=whatsapp' }))).toBe('/leads/L1?view=whatsapp')
    expect(notificationTarget(n({ lead_id: 'L1', link: '/elsewhere' }))).toBe('/leads/L1')
    expect(notificationTarget(n({ lead_id: 'L1' }))).toBe('/leads/L1')
    expect(notificationTarget(n({ link: '/automation?tab=history' }))).toBe('/automation?tab=history')
    expect(notificationTarget(n({ link: 'https://evil.example' }))).toBeNull()
  })
})
