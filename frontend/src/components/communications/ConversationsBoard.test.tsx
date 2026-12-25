import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ConversationsBoard } from './ConversationsBoard'
import { SendRules } from './SendRules'
import * as api from '@/lib/api'

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn((path: string) => Promise.resolve(path === '/communications/channels'
    ? { rules: { whatsapp_window_hours: 24, template_only_outside_window: true, opt_out_respected: true, per_lead_per_minute: 10, quiet_hours: { enabled: false, start: null, end: null } } }
    : { show: { all: 1, awaiting: 1, soon: 2, late: 0, unread: 0 }, where: { open: 1, snoozed: 0, closed: 0 }, channel: { all: 1, whatsapp: 0, email: 1 }, who: { all: 1, mine: 0, unassigned: 1 }, owners: [{ id: '22222222-2222-2222-2222-222222222222', name: 'مندوب أ', n: 2 }, { id: '33333333-3333-3333-3333-333333333333', name: 'مندوب ب', n: 1 }], approvals: 3 })),
  apiPost: vi.fn().mockResolvedValue({}),
  apiGetPaginated: vi.fn().mockResolvedValue({
    data: [{ lead: { id: 'l1', full_name: 'عميل' }, owner: null, owner_id: null, stage: 'new', qualification: null, unread: false, snoozed_until: null, closed: false, channel: 'email', direction: 'inbound', awaiting_reply: true, sla: null, preview: 'مرحبا', at: null }],
    meta: undefined,
  }),
}))
vi.mock('@/components/inbox/ThreadPanel', () => ({ ThreadPanel: ({ onBack, onContext }: { onBack: () => void; onContext: () => void }) => <div data-testid="inbox-thread"><button data-testid="stub-back" onClick={onBack} /><button data-testid="stub-ctx" onClick={onContext} /></div> }))
vi.mock('@/components/inbox/ContextPanel', () => ({ ContextPanel: () => <div data-testid="inbox-context" /> }))
vi.mock('@/components/inbox/NeedsAssignmentBoard', () => ({ NeedsAssignmentBoard: () => null }))

const wrap = (node: React.ReactNode, url: string) => <QueryClientProvider client={new QueryClient()}><MemoryRouter initialEntries={[url]}>{node}</MemoryRouter></QueryClientProvider>

describe('conversations board', () => {
  it('reads its selection from the address, so a card opens exactly the list it counted', async () => {
    render(wrap(<ConversationsBoard />, '/inbox?who=unassigned&channel=email&show=all'))
    await waitFor(() => expect(api.apiGetPaginated).toHaveBeenCalledWith('/inbox', expect.objectContaining({ unassigned: 1, channel: 'email' })))
    expect(screen.getByTestId('inbox-who-unassigned').className).toContain('bg-[var(--brand)]')
    expect(screen.getByTestId('inbox-channel-email').className).toContain('bg-[var(--brand)]')
  })

  it('has its own chips for conversations about to be late and for what waits for an approval', async () => {
    render(wrap(<ConversationsBoard />, '/inbox?show=soon'))
    await waitFor(() => expect(api.apiGetPaginated).toHaveBeenCalledWith('/inbox', expect.objectContaining({ soon: 1 })))
    expect(screen.getByTestId('inbox-show-soon').className).toContain('bg-[var(--brand)]')
    await waitFor(() => expect(screen.getByTestId('inbox-show-soon')).toHaveTextContent('2'))
    const chip = await screen.findByTestId('inbox-approvals-chip')
    expect(chip).toHaveTextContent('3')
    expect(chip).toHaveAttribute('href', '/inbox?tab=approvals')
  })

  it('opens the conversation beside the list with its context, and goes back keeping the list', async () => {
    render(wrap(<ConversationsBoard />, '/inbox'))
    expect(await screen.findByTestId('inbox-pick')).toBeTruthy()
    await userEvent.click(await screen.findByTestId('inbox-item'))
    expect(screen.getByTestId('inbox-thread')).toBeTruthy()
    expect(screen.getByTestId('inbox-context')).toBeTruthy()
    // On a phone the list is hidden while a conversation is open, never unmounted: back returns to it as it was.
    expect(screen.getByTestId('inbox-list-pane').className).toContain('max-lg:hidden')
    await userEvent.click(screen.getByTestId('stub-back'))
    expect(screen.queryByTestId('inbox-thread')).toBeNull()
    expect(screen.getByTestId('inbox-list-pane').className).not.toContain('max-lg:hidden')
  })
})

describe('period and project', () => {
  it('narrows the list and the counts by period, and keeps the choice in the address', async () => {
    render(wrap(<ConversationsBoard />, '/inbox?period=30&project=11111111-1111-1111-1111-111111111111'))
    await waitFor(() => expect(api.apiGetPaginated).toHaveBeenCalledWith('/inbox', expect.objectContaining({ period: '30', project: '11111111-1111-1111-1111-111111111111' })))
    await userEvent.click(await screen.findByTestId('inbox-period-7'))
    await waitFor(() => expect(api.apiGetPaginated).toHaveBeenCalledWith('/inbox', expect.objectContaining({ period: '7' })))
    expect(api.apiGet).toHaveBeenCalledWith('/inbox/counts', expect.objectContaining({ period: '7' }))
  })
})

describe('owner', () => {
  it('offers the colleagues who own conversations and narrows list and counts to the chosen one', async () => {
    render(wrap(<ConversationsBoard />, '/inbox'))
    await userEvent.click(await screen.findByTestId('inbox-owner-22222222-2222-2222-2222-222222222222'))
    await waitFor(() => expect(api.apiGetPaginated).toHaveBeenCalledWith('/inbox', expect.objectContaining({ owner: '22222222-2222-2222-2222-222222222222' })))
    expect(api.apiGet).toHaveBeenCalledWith('/inbox/counts', expect.objectContaining({ owner: '22222222-2222-2222-2222-222222222222' }))
  })
})

describe('send rules', () => {
  it('shows the window, the template rule and the opt-out, and says when quiet hours are off', async () => {
    render(wrap(<SendRules />, '/'))
    expect(await screen.findByTestId('rule-window')).toHaveTextContent('24')
    expect(screen.getByTestId('rule-template')).toBeTruthy()
    expect(screen.getByTestId('rule-optout')).toBeTruthy()
    expect(screen.getByTestId('rule-quiet')).toHaveTextContent('مطفأة')
  })
})
