import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import { TasksBoardPage } from './TasksBoard'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

const lead = { id: 'l1', name: 'سارة', phone: '0551112222', whatsapp: '966551112222', temperature: 'hot' }
const item = (over: Record<string, unknown>) => ({ kind: 'follow_up', id: 'f1', bucket: 'overdue', title: null, note: null, priority: null, due_at: '2026-12-22T08:00:00Z', lead, assignee: { id: 'u1', name: 'أحمد' }, ...over })

const board = (over: Record<string, unknown> = {}) => ({
  counts: { overdue: 1, today: 1, upcoming: 0 }, more: { overdue: false, today: false, upcoming: false },
  items: [item({}), item({ kind: 'task', id: 't1', bucket: 'today', title: 'أرسل المخطط' })],
  load: null, ...over,
})

describe('the tasks board', () => {
  beforeEach(() => vi.restoreAllMocks())

  it('groups calls and tasks by urgency and counts what it shows', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board() as never)
    renderWithProviders(<TasksBoardPage />)

    expect(await screen.findAllByTestId('board-card')).toHaveLength(2)
    expect(screen.getByTestId('count-overdue')).toHaveTextContent('1')
    expect(within(screen.getByTestId('lane-overdue')).getAllByTestId('board-card')).toHaveLength(1)
    expect(within(screen.getByTestId('lane-today')).getByText('أرسل المخطط')).toBeInTheDocument()
    expect(screen.queryByTestId('load-strip')).not.toBeInTheDocument()
  })

  it('finishes a follow-up and a task through the endpoints each already has', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board() as never)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue(null as never)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(null as never)
    renderWithProviders(<TasksBoardPage />)

    const cards = await screen.findAllByTestId('board-card')
    fireEvent.click(within(cards[0]).getByTestId('board-done'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/follow-ups/f1/complete', {}))
    fireEvent.click(within(screen.getByTestId('lane-today')).getByTestId('board-done'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/tasks/t1', { status: 'done' }))
  })

  it('postpones with one tap on a time chip', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board() as never)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(null as never)
    renderWithProviders(<TasksBoardPage />)

    const card = (await screen.findAllByTestId('board-card'))[0]
    fireEvent.click(within(card).getByTestId('board-postpone'))
    fireEvent.click(within(card).getByTestId('board-postpone-times-tomorrow'))
    // A call put off is a decision: the move waits for its reason, one more tap.
    expect(patch).not.toHaveBeenCalled()
    fireEvent.click(within(card).getByTestId('board-postpone-reasons-no_answer'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/follow-ups/f1', { due_at: expect.any(String), reason: 'no_answer' }))
  })

  it('moves a task on the time tap alone, since the server keeps a reason only for a follow-up', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board() as never)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(null as never)
    renderWithProviders(<TasksBoardPage />)

    await screen.findAllByTestId('board-card')
    const card = within(screen.getByTestId('lane-today')).getAllByTestId('board-card')[0]
    fireEvent.click(within(card).getByTestId('board-postpone'))
    fireEvent.click(within(card).getByTestId('board-postpone-times-three'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/tasks/t1', { due_at: expect.any(String) }))
  })

  it('shows each person\'s load to a manager and narrows the board to one', async () => {
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue(board({ load: [{ id: 'u1', name: 'أحمد', overdue: 2, today: 1, upcoming: 0 }, { id: 'u2', name: 'ليلى', overdue: 0, today: 0, upcoming: 0 }] }) as never)
    renderWithProviders(<TasksBoardPage />)

    expect(await screen.findByTestId('load-strip')).toBeInTheDocument()
    expect(screen.getByTestId('load-u2')).toHaveTextContent('—')
    fireEvent.click(screen.getByTestId('load-u1'))
    await waitFor(() => expect(get).toHaveBeenCalledWith('/tasks/board', { assignee: 'u1' }))
  })

  it('shows a dash, not a zero, while the counts are not loaded', () => {
    vi.spyOn(api, 'apiGet').mockReturnValue(new Promise(() => {}) as never)
    renderWithProviders(<TasksBoardPage />)

    expect(screen.getByTestId('count-overdue')).toHaveTextContent('—')
  })

  it('opens a cut lane in full on the same board instead of leaving for a list that lacks tasks', async () => {
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue(board({ counts: { overdue: 50, today: 1, upcoming: 0 }, more: { overdue: true, today: false, upcoming: false } }) as never)
    renderWithProviders(<TasksBoardPage />)

    fireEvent.click(await screen.findByTestId('more-overdue'))
    await waitFor(() => expect(get).toHaveBeenCalledWith('/tasks/board', { expand: ['overdue'] }))
  })

  it('has one chip per lane with its count, and flags urgent work and hot leads', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board({ items: [item({}), item({ kind: 'task', id: 't1', bucket: 'today', title: 'أرسل المخطط', priority: 'urgent' })] }) as never)
    renderWithProviders(<TasksBoardPage />)

    await screen.findAllByTestId('board-card')
    expect(screen.getByTestId('lane-switch-overdue')).toHaveTextContent('1')
    expect(screen.getByTestId('lane-switch-upcoming')).toHaveTextContent('0')
    expect(screen.getAllByTestId('board-flags').length).toBeGreaterThan(0)
    fireEvent.click(screen.getByTestId('lane-switch-today'))
    expect(screen.getByTestId('lane-switch-today')).toHaveAttribute('aria-checked', 'true')
  })
})
