import { queryOptions } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

export type SyncState = 'ok' | 'late' | 'failing' | 'backoff' | 'awaiting' | 'paused' | 'push'

export type ConnectionStatus = 'connected' | 'reconnect' | 'awaiting' | 'paused'
export type DeliveryStatus = 'ok' | 'partial' | 'late' | 'failing' | 'silent' | 'never' | 'idle'

export interface SyncRunShape {
  ran_at: string
  fetched: number
  created: number
  updated: number
  deduped: number
  failed: number
  pages: number
  window_from: string | null
  error: string | null
}

/** What became of the deliveries a pushed source received, by cause. A null count is a dash: nothing was ever counted. */
export const INBOUND_KINDS = ['refused', 'stale', 'malformed', 'failed', 'replay', 'duplicate'] as const
export type InboundKind = (typeof INBOUND_KINDS)[number]
/** The kinds that mean a delivery was not taken; replay and duplicate are information, not trouble. */
export const INBOUND_TROUBLE: readonly InboundKind[] = ['refused', 'stale', 'malformed', 'failed']
export type InboundTally = Record<InboundKind, { count: number | null; last_at: string | null }>

export interface SyncSource {
  id: string
  provider: string
  name: string | null
  mode: 'pull' | 'push'
  active: boolean
  state: SyncState
  last_synced_at: string | null
  last_attempt_at?: string | null
  last_success_at?: string | null
  checkpoint_at?: string | null
  connection?: { status: ConnectionStatus; reason: string | null }
  delivery?: { status: DeliveryStatus; reason: string | null; last_event_at: string | null }
  signature_rejections?: { count: number; last_at: string | null }
  /** Pushed sources only; null for a source we pull. */
  inbound?: InboundTally | null
  /** Pushed sources only: the quiet hours after which it is silent, and the owner's own number (null: measured or the type's default). */
  silence?: { hours: number; owner: number | null } | null
  last_event_at: string | null
  next_run_at: string | null
  last_error: string | null
  consecutive_failures: number
  unresolved_rows: number
  last_run: SyncRunShape | null
  day: { runs: number; fetched: number; created: number; updated: number; deduped: number; failed: number }
  trend: { ran_at: string; created: number; failed: number; error: boolean }[]
}

export interface SyncBoardData {
  sources: SyncSource[]
  totals: { sources: number; healthy: number; attention: number; awaiting: number }
  generated_at: string
}

export const syncHealthQuery = queryOptions({
  queryKey: ['sync-health'],
  queryFn: () => apiGet<SyncBoardData>('/integrations/sync-health'),
  refetchInterval: 60_000,
})

/** Segment widths of one pull, in percent of what it read. Nothing read means nothing drawn, never an empty bar of zeros. */
export function runSegments(run: SyncRunShape | null): { key: 'created' | 'updated' | 'deduped' | 'failed'; value: number; pct: number }[] {
  if (!run) return []
  const parts = (['created', 'updated', 'deduped', 'failed'] as const).map((key) => ({ key, value: run[key] }))
  const total = parts.reduce((sum, part) => sum + part.value, 0)
  if (total === 0) return []
  return parts.filter((part) => part.value > 0).map((part) => ({ ...part, pct: (part.value / total) * 100 }))
}

/** The numbers offered as chips for how long a pushed source may stay quiet; null is automatic. */
export const SILENCE_CHOICES: readonly (number | null)[] = [null, 6, 12, 24, 72, 168, 336]

/** Tone per state, as the product's own semantic colours. */
export const SYNC_TONE: Record<SyncState, string> = {
  ok: 'var(--color-success)',
  late: 'var(--color-warning)',
  failing: 'var(--color-danger)',
  backoff: 'var(--color-warning)',
  awaiting: 'var(--color-ink-subtle)',
  paused: 'var(--color-ink-subtle)',
  push: 'var(--color-info)',
}

/** Tone of the two separate answers: is the link standing, and are leads arriving. */
export const CONNECTION_TONE: Record<ConnectionStatus, string> = {
  connected: 'var(--color-success)',
  reconnect: 'var(--color-danger)',
  awaiting: 'var(--color-ink-subtle)',
  paused: 'var(--color-ink-subtle)',
}

export const DELIVERY_TONE: Record<DeliveryStatus, string> = {
  ok: 'var(--color-success)',
  partial: 'var(--color-warning)',
  late: 'var(--color-warning)',
  failing: 'var(--color-danger)',
  silent: 'var(--color-warning)',
  never: 'var(--color-ink-subtle)',
  idle: 'var(--color-ink-subtle)',
}
