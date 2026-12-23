import { apiGet, apiPatch, apiPost } from '@/lib/api'
import type { IntegrationState } from '@/features/integrationState'

export type HubTone = 'ok' | 'warn' | 'error' | 'idle' | 'paused'
export type HubAction = 'connect' | 'reconnect' | 'retry' | 'resume' | 'none'
export type FailureGroup = 'auth' | 'limit' | 'network' | 'data' | 'other'

export interface HubChannel {
  key: string
  kind: string
  tone: HubTone
  state: IntegrationState | null
  last_sync_at: string | null
  last_event_at: string | null
  next_run_at: string | null
  /** Null when nothing was ever counted: shown as a dash, never as zero. */
  rows_in: number | null
  rows_out: number | null
  failed: number
  error: string | null
  action: HubAction
  can_pause: boolean
  paused: boolean
  integration_id: string | null
}

export interface HubFailure {
  id: string
  channel: string
  kind: 'pull' | 'call' | 'sheet' | 'send' | 'inbound'
  group: FailureGroup
  reason: string
  at: string | null
  attempts: number
  count: number
  retryable: boolean
}

export interface RetryResult { id: string; ok: boolean; result: string }

export const hubQuery = {
  queryKey: ['integration-hub'] as const,
  queryFn: () => apiGet<{ channels: HubChannel[]; failed_total: number }>('/integrations/hub', undefined, { timeout: 12_000 }),
  staleTime: 20_000,
  retry: 1,
}

export const hubFailuresQuery = {
  queryKey: ['integration-hub', 'failures'] as const,
  queryFn: () => apiGet<{ failures: HubFailure[] }>('/integrations/hub/failures', undefined, { timeout: 12_000 }),
  staleTime: 20_000,
  retry: 1,
}

export const retryFailures = (ids: string[]) => apiPost<{ results: RetryResult[] }>('/integrations/hub/retry', { ids })

/** Pause or resume a pulled source through the same endpoint its own card uses. */
export const setSourceActive = (uuid: string, active: boolean) => apiPatch(`/integrations/${uuid}`, { is_active: active })

/** The failures of a channel that can be tried again from here. */
export const retryableOf = (failures: HubFailure[], channel: string) => failures.filter((f) => f.channel === channel && f.retryable)
