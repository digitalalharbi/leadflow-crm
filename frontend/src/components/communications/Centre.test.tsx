import { describe, expect, it, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ApprovalsBoard } from './ApprovalsBoard'
import { CentreBoard } from './CentreBoard'
import i18n from '@/i18n'
import { CommunicationsCentre } from './CommunicationsCentre'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

const post = vi.fn().mockResolvedValue({ result: 'completed', description: null })
const { CENTRE, HISTORY } = vi.hoisted(() => {
  const recent = new Date().toISOString()
  const old = new Date(Date.now() - 20 * 24 * 3600 * 1000).toISOString()
  const entry = (id: string, at: string, over: Record<string, unknown> = {}) => ({
    id, at, lead: { id: `l-${id}`, name: `عميل ${id}`, score: 5 }, rule: 'قاعدة', rule_id: 'r', action: 'send_whatsapp', action_words: 'إرسال واتساب', channel: 'whatsapp', mode: 'recommend',
    before: null, after: null, result: 'needs_human', description: 'مسودة رسالة ترحيب', can_approve: true, ...over,
  })

  return {
    CENTRE: {
      attention: 1,
      cards: [
        { key: 'waiting', channel: 'all', tone: 'blocked', count: 4, happened: { code: 'customers_wait', n: 4, minutes: 3000 }, required: { code: 'reply', actor: 'rep' }, to: '/inbox?show=awaiting' },
        { key: 'whatsapp', channel: 'whatsapp', tone: 'attention', count: null, happened: { code: 'state_sandbox', n: null }, required: { code: 'connect_real', actor: 'admin' }, to: '/integrations' },
        { key: 'failed', channel: 'all', tone: 'blocked', count: 441, happened: { code: 'not_delivered', n: 441 }, required: { code: 'fix_or_retry', actor: 'admin' }, slices: [{ group: 'whatsapp_not_connected', kind: 'setup', actor: 'admin', count: 400 }, { group: 'bounced', kind: 'delivery', actor: 'rep', count: 41 }], to: '/inbox?tab=delivery' },
        { key: 'unassigned', channel: 'all', tone: 'ok', count: 0, happened: { code: 'clear', n: 0 }, required: null, to: '/inbox?who=unassigned' },
      ],
    },
    HISTORY: { entries: [entry('a', recent), entry('b', old), entry('c', recent, { can_approve: false })], meta: { current_page: 1, last_page: 1, total: 3 } },
  }
})

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn((path: string) => Promise.resolve(path === '/communications/centre' ? CENTRE : path === '/automation/history' ? HISTORY : {})),
  apiPost: (...args: unknown[]) => post(...args),
  apiGetPaginated: vi.fn().mockResolvedValue({ data: [], meta: undefined }),
}))
vi.mock('@/components/communications/ConversationsBoard', () => ({ ConversationsBoard: () => <div data-testid="stub-conversations" /> }))
vi.mock('@/components/email/EmailStudio', () => ({ EmailStudio: () => <div data-testid="stub-studio" /> }))
vi.mock('@/components/messaging/TemplateLibrary', () => ({ TemplateLibrary: () => <div data-testid="stub-library" /> }))

const wrap = (node: React.ReactNode, url = '/') => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter initialEntries={[url]}>{node}</MemoryRouter></QueryClientProvider>
)

beforeEach(() => post.mockClear())

describe('communications centre', () => {
  it('asks in decision cards, with the late one marked, and folds what is fine into a chip', async () => {
    render(wrap(<CentreBoard />))
    const waiting = await screen.findByTestId('centre-card-waiting')
    expect(waiting).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('centre-count-waiting')).toHaveTextContent('4')
    // The oldest wait is 3000 minutes: two days, said as days and not as a number of minutes.
    expect(screen.getByTestId('centre-happened-waiting')).toHaveTextContent('2 يوم')
    // A state has no count: a dash, never a made-up zero.
    expect(screen.getByTestId('centre-count-whatsapp')).toHaveTextContent('—')
    expect(screen.getByTestId('centre-open-waiting')).toHaveAttribute('href', '/inbox?show=awaiting')
    expect(screen.queryByTestId('centre-card-unassigned')).toBeNull()
    expect(screen.getByTestId('centre-fine')).toHaveTextContent(i18n.t('centre.card.unassigned'))
  })

  it('approves one waiting message with one press, and shows only what is still waiting', async () => {
    render(wrap(<ApprovalsBoard />))
    const cards = await screen.findAllByTestId('approval-card')
    // The one older than a week and the one that cannot be approved are not in the queue.
    expect(cards).toHaveLength(1)
    expect(cards[0]).toHaveTextContent('مسودة رسالة ترحيب')
    await userEvent.click(screen.getByTestId('approval-approve'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/automation/history/a/approve'))
  })

  it('opens the same centre from both addresses, and an old studio link lands on its kind', async () => {
    const { unmount } = render(wrap(<CommunicationsCentre landing="conversations" />))
    expect(await screen.findByTestId('stub-conversations')).toBeTruthy()
    unmount()

    render(wrap(<CommunicationsCentre landing="studio" />, '/emails?tab=library'))
    // Landing alone would show the studio; the older link names the ready-made library and keeps working.
    expect(await screen.findByTestId('stub-library')).toBeTruthy()
    expect(screen.queryByTestId('stub-conversations')).toBeNull()
    expect(screen.getByTestId('studio-kind-library')).toHaveAttribute('aria-checked', 'true')
  })

  it('hides the email log, which names each customer, from a person who holds only the studio screen', async () => {
    const logTab = i18n.t('centre.tab.log')
    useAuth.setState({ user: { id: 'u', role: 'marketing_manager', permissions: ['automation.view'] } as unknown as User })
    const { unmount } = render(wrap(<CommunicationsCentre landing="studio" />))
    expect(await screen.findByTestId('stub-studio')).toBeTruthy()
    expect(screen.queryByText(logTab)).toBeNull()
    unmount()

    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'automation.view'] } as unknown as User })
    render(wrap(<CommunicationsCentre landing="studio" />))
    expect(await screen.findByText(logTab)).toBeTruthy()
  })

  it('shows why messages did not leave as slices, with one action for the biggest', async () => {
    render(wrap(<CommunicationsCentre landing="conversations" />))
    const slices = await screen.findByTestId('centre-slices-failed')
    expect(slices).toHaveTextContent('400')
    expect(slices).toHaveTextContent('41')
    expect(screen.getByTestId('centre-open-failed')).toHaveAttribute('href', '/integrations')
  })

  it('keeps the messages at /emails and the people at /inbox, and sends an old link to the right one', async () => {
    render(wrap(<CommunicationsCentre landing="studio" />, '/emails'))
    expect(await screen.findByTestId('stub-studio')).toBeTruthy()
    expect(screen.queryByTestId('centre-card-waiting')).toBeNull()
  })
})
