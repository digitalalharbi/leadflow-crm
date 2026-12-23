import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { RepairBoard } from './RepairBoard'
import { undoDaysLeft } from '@/features/dataRepairs'

const summary = (can_apply = true) => ({
  kinds: [
    { kind: 'attribution', fixable: 2, needs_person: 0, more: true },
    { kind: 'duplicates', fixable: 0, needs_person: 0, more: false },
    { kind: 'stuck_state', fixable: 1, needs_person: 1, more: false },
    { kind: 'stuck_messages', fixable: 0, needs_person: 0, more: false },
    { kind: 'counts', fixable: 0, needs_person: 0, more: false },
  ],
  can_apply,
  undo_days: 30,
})

const proposal = (key: string, label: string) => ({
  key, label, applicable: true, evidence: 'payload', extra: {},
  changes: [{ field: 'campaign_name', before: null, after: 'حملة الشتاء' }, { field: 'campaign_ref_id', before: null, after: null }],
})

function mount(opts: { canApply?: boolean; applied?: unknown[] } = {}) {
  const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ applied: ['r1'], skipped: 0, restored: 1, conflicts: 0 } as never)
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
    if (url === '/data-quality/repairs') return summary(opts.canApply ?? true) as never
    if (url === '/data-quality/repairs/applied') return (opts.applied ?? []) as never
    if (url.endsWith('/stuck_state')) return { items: [{ ...proposal('s1', 'عميل عالق'), changes: [{ field: 'status', before: 'new', after: 'contacted' }] }, { key: 's2', label: 'خسر بلا سبب', applicable: false, evidence: 'needs_person', changes: [], extra: {} }], next: null, meta: {} } as never

    return { items: [proposal('a1', 'عميل أول'), proposal('a2', 'عميل ثان')], next: null, meta: {} } as never
  })
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter><RepairBoard /></MemoryRouter>
    </QueryClientProvider>,
  )

  return post
}

describe('RepairBoard', () => {
  beforeEach(async () => {
    vi.restoreAllMocks()
    await i18n.changeLanguage('en')
  })

  it('shows a card per problem type with its count, a plus where more exist, and a tick where clean', async () => {
    mount()

    expect(await screen.findByTestId('repair-count-attribution')).toHaveTextContent('2+')
    expect(screen.getByTestId('repair-count-stuck_state')).toHaveTextContent('2')
    expect(screen.queryByTestId('repair-count-duplicates')).toBeNull()
  })

  it('previews the exact rows with before and after, and applies one or the shown batch', async () => {
    const post = mount()

    const rows = await screen.findAllByTestId('repair-row')
    expect(rows).toHaveLength(2)
    expect(within(rows[0]).getByText('Campaign')).toBeInTheDocument()

    fireEvent.click(within(rows[0]).getByTestId('repair-apply'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/data-quality/repairs/attribution/apply', { keys: ['a1'] }))

    fireEvent.click(screen.getByTestId('repair-apply-all'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/data-quality/repairs/attribution/apply', { keys: ['a1', 'a2'] }))
  })

  it('leaves what only a person can decide with no apply control', async () => {
    mount()

    fireEvent.click(await screen.findByTestId('repair-kind-stuck_state'))
    const rows = await waitFor(async () => {
      const found = await screen.findAllByTestId('repair-row')
      expect(found).toHaveLength(2)

      return found
    })

    expect(within(rows[0]).getByTestId('repair-apply')).toBeInTheDocument()
    expect(within(rows[1]).queryByTestId('repair-apply')).toBeNull()
    expect(within(rows[1]).getByText('Needs your decision')).toBeInTheDocument()
  })

  it('hides every write control from someone who may only read', async () => {
    mount({ canApply: false })

    await screen.findAllByTestId('repair-row')
    expect(screen.queryByTestId('repair-apply')).toBeNull()
    expect(screen.queryByTestId('repair-apply-all')).toBeNull()
  })

  it('lists applied repairs with the days left and an undo chip, and undoes by id', async () => {
    const soon = new Date(Date.now() + 5 * 86_400_000).toISOString()
    const post = mount({
      applied: [
        { id: 'r1', kind: 'attribution', label: 'عميل أول', status: 'applied', fields: ['campaign_name'], by: 'x', applied_at: new Date().toISOString(), expires_at: soon, can_undo: true },
        { id: 'r2', kind: 'duplicates', label: 'مكرر', status: 'undone', fields: [], by: 'x', applied_at: new Date().toISOString(), expires_at: soon, can_undo: false },
      ],
    })

    fireEvent.click(await screen.findByTestId('repair-tab-applied'))
    const rows = await screen.findAllByTestId('repair-applied-row')
    expect(rows).toHaveLength(2)
    expect(within(rows[0]).getByText('5 days')).toBeInTheDocument()
    expect(within(rows[1]).queryByTestId('repair-undo')).toBeNull()

    fireEvent.click(within(rows[0]).getByTestId('repair-undo'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/data-quality/repairs/applied/r1/undo'))
  })

  it('counts whole days left and never goes below zero', () => {
    const now = Date.parse('2026-12-23T00:00:00Z')
    expect(undoDaysLeft('2027-01-22T00:00:00Z', now)).toBe(30)
    expect(undoDaysLeft('2026-12-20T00:00:00Z', now)).toBe(0)
  })
})
