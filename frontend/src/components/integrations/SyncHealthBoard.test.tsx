import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { SyncHealthBoard } from './SyncHealthBoard'
import { runSegments, syncHealthQuery, type SyncBoardData, type SyncSource } from '@/features/syncHealth'

const source = (over: Partial<SyncSource>): SyncSource => ({
  id: 'u1', provider: 'tiktok', name: 'مصدر', mode: 'pull', active: true, state: 'ok',
  last_synced_at: '2026-12-23T10:00:00Z', last_event_at: null, next_run_at: '2026-12-23T10:05:00Z',
  last_error: null, consecutive_failures: 0, unresolved_rows: 0,
  last_run: { ran_at: '2026-12-23T10:00:00Z', fetched: 10, created: 3, updated: 2, deduped: 4, failed: 1, pages: 2, window_from: null, error: null },
  day: { runs: 1, fetched: 10, created: 3, updated: 2, deduped: 4, failed: 1 },
  trend: [{ ran_at: '2026-12-23T10:00:00Z', created: 3, failed: 1, error: false }],
  ...over,
})

function renderBoard(sources: SyncSource[]) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const data: SyncBoardData = { sources, totals: { sources: sources.length, healthy: 1, attention: 1, awaiting: 0 }, generated_at: '2026-12-23T10:01:00Z' }
  client.setQueryData(syncHealthQuery.queryKey, data)
  return render(
    <QueryClientProvider client={client}>
      <SyncHealthBoard />
    </QueryClientProvider>,
  )
}

describe('runSegments', () => {
  it('draws nothing for a source that was never read, not a bar of zeros', () => {
    expect(runSegments(null)).toEqual([])
    expect(runSegments(source({ last_run: { ...source({}).last_run!, created: 0, updated: 0, deduped: 0, failed: 0 } }).last_run)).toEqual([])
  })

  it('splits one pull into shares that add up to the whole', () => {
    const parts = runSegments(source({}).last_run)
    expect(parts.map((p) => p.key)).toEqual(['created', 'updated', 'deduped', 'failed'])
    expect(parts.reduce((sum, p) => sum + p.pct, 0)).toBeCloseTo(100)
  })
})

describe('SyncHealthBoard', () => {
  it('shows each source with its last pull, its numbers and its next run', () => {
    renderBoard([source({}), source({ id: 'u2', provider: 'snapchat', state: 'failing', last_error: 'Snapchat Marketing API error: 401', unresolved_rows: 2 })])

    expect(screen.getByTestId('sync-health-tiktok')).toHaveAttribute('data-state', 'ok')
    expect(screen.getByTestId('sync-health-snapchat')).toHaveAttribute('data-state', 'failing')
    expect(screen.getAllByTestId('sync-health-stats')[0]).toHaveTextContent('10')
    expect(screen.getByTestId('sync-health-error')).toHaveTextContent('401')
    expect(screen.getByTestId('sync-health-unresolved')).toHaveTextContent('2')
  })

  it('says nothing instead of zeros for a source that was never read', () => {
    renderBoard([source({ state: 'awaiting', last_synced_at: null, last_run: null, trend: [] })])

    expect(screen.getByTestId('sync-health-stats')).toHaveTextContent('—')
    expect(screen.queryByTestId('sync-health-error')).toBeNull()
  })

  it('tells the link apart from the delivery, and shows refused signatures', () => {
    renderBoard([
      source({
        provider: 'snapchat', mode: 'push', state: 'push',
        connection: { status: 'connected', reason: null },
        delivery: { status: 'failing', reason: 'signature_rejected', last_event_at: null },
        signature_rejections: { count: 4, last_at: '2026-12-23T10:00:00Z' },
      }),
    ])

    expect(screen.getByTestId('sync-health-connection')).toHaveAttribute('data-status', 'connected')
    expect(screen.getByTestId('sync-health-delivery')).toHaveAttribute('data-status', 'failing')
    expect(screen.getByTestId('sync-health-rejected')).toHaveTextContent('4')
  })

  it('shows no refused-signature chip when none was refused', () => {
    renderBoard([source({ connection: { status: 'connected', reason: null }, delivery: { status: 'ok', reason: null, last_event_at: null }, signature_rejections: { count: 0, last_at: null } })])
    expect(screen.queryByTestId('sync-health-rejected')).toBeNull()
    expect(screen.getByTestId('sync-health-truth')).toBeInTheDocument()
  })
  it('shows a pull source whose own push is refused as partial, with the refusal count', () => {
    renderBoard([
      source({
        provider: 'meta', mode: 'pull',
        connection: { status: 'connected', reason: null },
        delivery: { status: 'partial', reason: 'signature_rejected', last_event_at: null },
        signature_rejections: { count: 2, last_at: '2026-12-24T10:00:00Z' },
      }),
    ])

    expect(screen.getByTestId('sync-health-delivery')).toHaveAttribute('data-status', 'partial')
    expect(screen.getByTestId('sync-health-rejected')).toHaveTextContent('2')
  })
})
