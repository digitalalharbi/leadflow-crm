import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ContextPanel } from './ContextPanel'
import type { InboxItem } from '@/features/inbox'

vi.mock('@/features/leads', () => ({
  fetchLead: vi.fn().mockResolvedValue({ lead: { id: 'l1', status: 'new', phone: null, whatsapp: null, project: { id: 'p', name: 'مشروع الاختبار' }, platform: 'snapchat', campaign_name: null, next_follow_up_at: null } }),
  fetchAssignableUsers: vi.fn().mockResolvedValue([]),
  assignLead: vi.fn(),
}))

const item = { lead: { id: 'l1', full_name: 'عميل' }, owner: null, owner_id: null, stage: 'new', qualification: null, unread: false, snoozed_until: null, closed: false, channel: 'whatsapp', direction: 'inbound', awaiting_reply: true, sla: null, preview: 'x', at: null } as unknown as InboxItem

describe('inbox context panel', () => {
  it('shows the lead\'s own data and a dash for what is absent, never a zero', async () => {
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ContextPanel item={item} onBack={() => {}} /></MemoryRouter></QueryClientProvider>)
    expect(await screen.findByText('مشروع الاختبار')).toBeTruthy()
    expect(screen.getByTestId('ctx-phone')).toHaveTextContent('—')
    expect(screen.getByTestId('ctx-next')).toHaveTextContent('—')
    expect(screen.getByTestId('ctx-source')).toHaveTextContent('snapchat')
  })

  it('keeps an old conversation readable: no name is a dash, a very long name is clipped with the full name on hover, no owner is a dash', async () => {
    const long = 'اسم عميل قديم طويل جدًا '.repeat(12)
    const { unmount } = render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ContextPanel item={{ ...item, lead: { id: 'l1', full_name: long } }} onBack={() => {}} /></MemoryRouter></QueryClientProvider>)
    const heading = await screen.findByRole('heading', { level: 3 })
    expect(heading.className).toContain('truncate')
    expect(heading).toHaveAttribute('title', long)
    unmount()
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ContextPanel item={{ ...item, lead: { id: 'l1', full_name: null } }} onBack={() => {}} /></MemoryRouter></QueryClientProvider>)
    expect(await screen.findByRole('heading', { level: 3 })).toHaveTextContent('—')
  })
})
