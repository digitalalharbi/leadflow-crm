import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MyDayPage } from './MyDay'
import { teamLink } from '@/features/myDay'
import { useAuth } from '@/stores/auth'

const post = vi.fn().mockResolvedValue({ recorded: 'ok', next: null })
const patch = vi.fn().mockResolvedValue({})
const soon = new Date(Date.now() + 10 * 60_000).toISOString()

const board = {
  items: [
    { id: 'a', name: 'عميل جديد', phone: '0500000001', whatsapp: '966500000001', city: 'الرياض', status: 'new', temperature: null, kind: 'first_contact', kinds: ['first_contact'], sla: { kind: 'first_contact', deadline: soon, minutes_left: 10, state: 'ok', target_minutes: 15, basis: 'project' }, message: { text: 'هلا', footer: 'للإيقاف أرسل: إيقاف', full: 'هلا\n\nللإيقاف أرسل: إيقاف' }, waiting_since: null, due_at: null, follow_up_id: null, appointment_at: null },
    { id: 'b', name: 'متابعة متأخرة', phone: '0500000002', whatsapp: '966500000002', city: null, status: 'contacted', temperature: null, kind: 'overdue', kinds: ['overdue', 'reply'], sla: null, waiting_since: null, due_at: new Date(Date.now() - 3_600_000).toISOString(), follow_up_id: 'f1', appointment_at: null },
    { id: 'c', name: 'زيارة اليوم', phone: null, whatsapp: null, city: null, status: 'appointment', temperature: null, kind: 'appointment', kinds: ['appointment'], sla: null, waiting_since: null, due_at: null, follow_up_id: null, appointment_at: new Date().toISOString() },
    { id: 'd', name: 'بلا مسؤول', phone: '0500000004', whatsapp: null, city: null, status: 'new', temperature: null, kind: 'unassigned', kinds: ['unassigned'], sla: null, waiting_since: null, due_at: null, follow_up_id: null, appointment_at: null, project: { id: 'p1', name: 'مشروع أ' }, priority: false, unassigned_reason: 'at_capacity', can_claim: true },
  ],
  counts: { sla_breached: 0, first_contact: 1, reply: 1, ready: 0, appointment: 1, overdue: 1, today: 0, unassigned: 1, total: 4 },
  truncated: false,
  snooze: { hour: '2026-12-23T10:00:00Z', tonight: '2026-12-23T17:00:00Z', tomorrow: '2026-12-24T06:00:00Z' },
  generated_at: new Date().toISOString(),
}

const risk = { items: [{ id: 'b', name: 'متابعة متأخرة', phone: '0500000002', whatsapp: '966500000002', project: null, status: 'contacted', temperature: 'hot', priority: false, breached: false, due_at: new Date(Date.now() - 3 * 86_400_000).toISOString() }, { id: 'z', name: null, phone: null, whatsapp: null, project: null, status: 'contacted', temperature: null, priority: true, breached: true, due_at: null }], total: 1603, breached: 1, generated_at: new Date().toISOString() }

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((url: string) => Promise.resolve(url === '/my-day' ? board : url === '/my-day/risk' ? risk : { reps: [], idle: 0, unassigned: 0, totals: { open: 0, late: 0, no_touch: 0, waiting: 0 } })),
  apiPost: (...args: unknown[]) => post(...args),
  apiPatch: (...args: unknown[]) => patch(...args),
}))

function mount() {
  useAuth.setState({ user: { id: 'u', role: 'sales', permissions: ['leads.view', 'leads.execute'] } as never })

  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><MyDayPage /></MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('My day', () => {
  it('lists every kind in server order, with a countdown on the first contact and a count per kind', async () => {
    mount()
    const first = await screen.findByTestId('day-card-a')
    expect(first.getAttribute('data-tone')).toBe('warn')
    expect(screen.getByTestId('sla-a').getAttribute('data-state')).toBe('ok')
    expect(screen.getAllByTestId(/^day-card-/)).toHaveLength(4)
    // The chip's count is the server's; picking a kind shows the leads that carry it (a lead on two lists shows under both).
    await userEvent.click(screen.getByTestId('day-kind-reply'))
    expect(screen.getAllByTestId(/^day-card-/)).toHaveLength(1)
    expect(screen.getByTestId('day-card-b')).toBeTruthy()
  })

  it('draws every number on a chip as the length of the list it opens', async () => {
    mount()
    await screen.findByTestId('day-card-a')
    for (const kind of ['first_contact', 'reply', 'appointment', 'overdue', 'today', 'unassigned'] as const) {
      await userEvent.click(screen.getByTestId(`day-kind-${kind}`))
      const rows = screen.queryAllByTestId(/^day-card-/)
      expect(rows).toHaveLength(board.counts[kind])
    }
    expect(board.truncated).toBe(false)
  })

  it('shows where the first-contact deadline comes from, and opens WhatsApp with the sequence wording and its opt-out line', async () => {
    mount()
    const clock = await screen.findByTestId('sla-a')
    expect(clock.getAttribute('title')).toContain('15')
    const wa = screen.getByTestId('wa-a').getAttribute('href') ?? ''
    expect(decodeURIComponent(wa)).toContain('للإيقاف أرسل: إيقاف')
    // A lead with no sequence message opens a plain chat.
    expect(screen.getByTestId('wa-b').getAttribute('href')).toBe('https://wa.me/966500000002')
  })

  it('completes with one tap, snoozes a follow-up with a chip, and offers neither on a visit', async () => {
    mount()
    await userEvent.click(await screen.findByTestId('done-a'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/work/outcome', expect.objectContaining({ lead_id: 'a', outcome: 'contacted' })))

    await userEvent.click(screen.getByTestId('snooze-tonight-b'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/follow-ups/f1', { due_at: '2026-12-23T17:00:00Z' }))

    expect(screen.queryByTestId('done-c')).toBeNull()
    expect(screen.queryByTestId('snooze-hour-a')).toBeNull()
  })

  it('lets a person take an unassigned lead, with the reason distribution left it', async () => {
    post.mockClear()
    mount()
    const card = await screen.findByTestId('day-card-d')
    expect(card.textContent).toContain('الكل وصل سعته')
    expect(screen.queryByTestId('call-d')).toBeNull()
    await userEvent.click(screen.getByTestId('claim-d'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/leads/d/claim'))
  })

  it('puts a follow-up off with a reason and a date', async () => {
    patch.mockClear()
    mount()
    await userEvent.click(await screen.findByTestId('snooze-why-b'))
    const sheet = await screen.findByTestId('snooze-sheet')
    await userEvent.click(within(sheet).getByTestId('snooze-reason-waiting_docs'))
    await userEvent.click(within(sheet).getByTestId('snooze-when-tomorrow'))
    await userEvent.click(screen.getByTestId('snooze-save'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/follow-ups/f1', { due_at: '2026-12-24T06:00:00Z', reason: 'waiting_docs' }))
  })

  it('logs the result and the next call in one save', async () => {
    post.mockClear()
    mount()
    await userEvent.click(await screen.findByTestId('outcome-a'))
    const sheet = await screen.findByTestId('outcome-sheet')
    await userEvent.click(within(sheet).getByTestId('sheet-outcome-no_answer'))
    await userEvent.click(within(sheet).getByTestId('sheet-when-tomorrow'))
    await userEvent.click(screen.getByTestId('sheet-save'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/work/outcome', expect.objectContaining({ lead_id: 'a', outcome: 'no_answer', follow_up_at: '2026-12-24T06:00:00Z' })))
  })

  it('does not offer the team view to a rep', async () => {
    mount()
    await screen.findByTestId('day-list')
    expect(screen.queryByTestId('day-view')).toBeNull()
  })

  it('opens each team number on the list the server counted it from', () => {
    expect(teamLink('r1', 'late')).toBe('/leads?assigned_to=r1&late=1')
    expect(teamLink('r1', 'waiting')).toBe('/leads?assigned_to=r1&view=reply_waiting')
    expect(teamLink('r1', 'no_touch')).toBe('/leads?assigned_to=r1&view=uncontacted')
  })

  it('shows the server-ranked at-risk customers, legacy rows included, and the total opens the late list', async () => {
    mount()
    const card = await screen.findByTestId('day-risk')
    expect(within(card).getByTestId('risk-b')).toBeTruthy()
    expect(within(card).getByTestId('risk-call-b').getAttribute('href')).toBe('tel:0500000002')
    // A lead with no name, no phone and no promise still renders.
    expect(within(card).getByTestId('risk-z').textContent).toContain('—')
    // The number is the server's real total, not the cards on screen, and it links to the list that counts it.
    expect(within(card).getByTestId('day-risk-all').textContent).toContain('1603')
    expect(within(card).getByTestId('day-risk-all').getAttribute('href')).toBe('/leads?late=1')
  })

  it('books a visit from the card without leaving the day', async () => {
    mount()
    await userEvent.click(await screen.findByTestId('visit-a'))
    expect(await screen.findByRole('dialog')).toBeTruthy()
    expect(screen.queryByTestId('visit-d')).toBeNull()
  })
})
