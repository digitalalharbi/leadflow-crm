import { queryOptions } from '@tanstack/react-query'
import { apiGet, apiPost } from '@/lib/api'

export type CatchupStatus = 'queued' | 'running' | 'done' | 'failed' | 'stalled' | 'unreconciled'

export interface Catchup {
  id: string
  status: CatchupStatus
  since: string | null
  checkpoint_at: string | null
  fetched: number
  processed: number
  progress: number | null
  created: number
  duplicates: number
  skipped: number
  failed: number
  attempts: number
  before: { events: number; leads: number } | null
  after: { events: number; leads: number } | null
  new_leads: number | null
  error: string | null
  /** True when every row the source returned ended somewhere; false when the numbers do not close; null while it runs or after a failure. */
  reconciled?: boolean | null
  started_at: string | null
  finished_at: string | null
}

export interface CatchupList {
  supported: boolean
  max_days: number
  catchups: Catchup[]
}

/** How far back a person can ask, as options (days). */
export const CATCHUP_SPANS = [7, 30, 90, 180] as const

export const catchupsQuery = (integrationId: string) =>
  queryOptions({
    queryKey: ['integration-catchups', integrationId],
    queryFn: () => apiGet<CatchupList>(`/integrations/${integrationId}/catch-ups`),
    // Watching one that is running; quiet otherwise.
    refetchInterval: (query) => {
      const latest = query.state.data?.catchups[0]
      return latest && (latest.status === 'queued' || latest.status === 'running') ? 4_000 : false
    },
  })

export const startCatchup = (integrationId: string, since: string) => apiPost<Catchup>(`/integrations/${integrationId}/catch-ups`, { since })
export const resumeCatchup = (integrationId: string, catchupId: string) => apiPost<Catchup>(`/integrations/${integrationId}/catch-ups/${catchupId}/resume`)

const pad = (n: number) => String(n).padStart(2, '0')

/** The date `days` ago as the calendar day the server expects (the local day, not UTC). */
export function sinceDate(days: number, now: Date = new Date()): string {
  const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() - days)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** A catch-up can be started again only when it stopped; a running one is watched, not restarted. */
export const canResume = (c: Catchup) => c.status === 'failed' || c.status === 'stalled' || c.status === 'unreconciled'
