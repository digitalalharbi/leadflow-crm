import { fireEvent, screen, waitFor } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { apiGet } from '@/lib/api'
import { AuditPage } from './Audit'

const entry = (id: string, over: Record<string, unknown>) => ({ id, at: '2026-12-20T10:00:00Z', category: 'status', action: 'lead.status_changed', actor: null, subject: null, before: null, after: null, source: 'user', lead_id: null, ...over })
const { all } = vi.hoisted(() => ({ all: [] as Array<Record<string, unknown>> }))

// The server's answer: the rows are a page, the figures are counted over the whole window (here 250 rows the page never holds).
vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((_path: string, params: Record<string, string | number> = {}) => {
    const rows = all.filter((e) => (!params.category || e.category === params.category) && (!params.source || e.source === params.source) && (!params.actor || e.actor_id === params.actor) && (!params.action || e.action === params.action))

    return Promise.resolve({
      entries: rows.slice(0, Number(params.limit ?? 100)),
      categories: [],
      summary: {
        total: rows.length === all.length ? 250 : rows.length,
        categories: { assignment: 120, status: 100, automation: 30 },
        sources: { user: 200, automation: 30, system: 20 },
        actors: [{ id: 'p1', name: 'منى', count: 140 }],
        buckets: [{ key: '2026-12-20', count: 250 }],
        monthly: false,
      },
    })
  }),
}))

describe('audit board', () => {
  it('shows the server count for the whole window (not the loaded page), and a filter is asked of the server', async () => {
    all.push(
      entry('1', { actor: 'منى', actor_id: 'p1', category: 'assignment', action: 'lead.assigned', subject: 'س'.repeat(120) }),
      entry('2', { actor: 'منى', actor_id: 'p1', category: 'status' }),
      // A row from an older record: no actor, no date, a kind this version never heard of.
      entry('3', { at: null, category: 'brand_new_kind', action: 'something.new', source: 'automation' }),
    )
    renderWithProviders(<AuditPage />)

    expect(await screen.findByTestId('audit-list')).toBeInTheDocument()
    // Three rows are loaded; the card says 120 because 120 is what the window holds.
    expect(screen.getByTestId('audit-card-assignment')).toHaveTextContent('120')
    expect(screen.getByTestId('audit-total')).toHaveTextContent('250')
    expect(screen.getByTestId('audit-actor-0')).toHaveTextContent('140')
    expect(document.body.textContent).not.toMatch(/NaN|undefined|Invalid/)

    fireEvent.click(screen.getByTestId('audit-cat-assignment'))
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/audit', expect.objectContaining({ category: 'assignment' })))
    expect(screen.getByTestId('audit-cat-assignment')).toHaveAttribute('aria-pressed', 'true')
    await waitFor(() => expect(screen.getAllByTestId(/^audit-(lead|something)/)).toHaveLength(1))
    expect(screen.getByTestId('audit-visible')).toHaveTextContent('1 / 250')

    // An action is a chip, asked of the server by its key.
    fireEvent.click(screen.getByTestId('audit-cat-assignment'))
    fireEvent.click(await screen.findByTestId('audit-action-lead.assigned'))
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/audit', expect.objectContaining({ action: 'lead.assigned' })))

    fireEvent.click(screen.getByTestId('audit-reset'))
    fireEvent.click(screen.getByTestId('audit-actor-0'))
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/audit', expect.objectContaining({ actor: 'p1' })))
  })
})
