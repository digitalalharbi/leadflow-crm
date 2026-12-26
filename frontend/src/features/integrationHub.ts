import { apiGet, apiPatch, apiPost } from '@/lib/api'
import type { IntegrationState } from '@/features/integrationState'

export type HubTone = 'ok' | 'warn' | 'error' | 'idle' | 'paused'
export type HubAction = 'connect' | 'reconnect' | 'retry' | 'resume' | 'test' | 'review' | 'none'
export type HubStatus = 'awaiting_credentials' | 'idle' | 'connected' | 'expiring' | 'backing_off' | 'failing' | 'reconnect' | 'paused'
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
  /** The truth in one word; null for a channel that has no connection of its own (the product's own mail). */
  status: HubStatus | null
  /** When the grant itself ends, when the platform said so. A token a refresh token renews is never a date here. */
  expires_at: string | null
  backing_off_until: string | null
  /** Null where a channel is not approved on a platform; false while the console holds no app keys. */
  oauth_available: boolean | null
  /** Which existing test endpoint answers for this channel. */
  test_via: 'ads' | 'integration' | null
  /** Ad accounts chosen on this connection; null where a channel is not an ad connection. */
  linked_accounts?: number | null
  /** Permissions the approval asked for that the person did not grant; null/absent where the platform never said (unknown, not "none"). */
  missing_scopes?: string[] | null
  /**
   * Set only while the channel's real sends are refused for a reason of its own set-up and none has gone through since:
   * why, whose move it is, since when, and what is stopped meanwhile. Absent or null when nothing is wrong.
   */
  /** The last read that counted and why the channel is not current; null for a channel nothing reads or receives. */
  sync?: { last_success_at: string | null; last_attempt_at: string | null; reason: string | null; actor: 'owner' | 'admin' | null; unresolved_rows: number; consecutive_failures: number } | null
  /** Email only: whether a customer's reply can come back at all (own mailbox or an inbound address). */
  receive?: { possible: boolean; via: string | null } | null
  /** The one thing recommended, in the shape of a recommended action (signal, reason, action, who, sensitive); null when nothing is wrong. */
  recommended?: { signal_kind: string; signal_ref: string; action: 'retry_sync' | 'reconnect_channel' | 'fix_channel'; reason: string; owner_role: string | null; sensitive: boolean } | null
  send_down?: { group: string; actor: 'owner' | 'admin' | 'rep' | 'none' | null; failures: number; since: string | null; holds: { rules: number; campaigns: number } } | null
}

/** What one project received through each channel in the period; present only when the hub was asked about a project. */
export interface HubProjectIntake { project_id: string; days: number; total: number; by_channel: Record<string, number> }

export interface HubFailure {
  id: string
  channel: string
  kind: 'pull' | 'call' | 'sheet' | 'send' | 'inbound'
  group: FailureGroup
  /** Whose problem it is (credential, permission, timeout, provider, server, data); null on an older server. */
  category?: string
  reason: string
  at: string | null
  attempts: number
  count: number
  retryable: boolean
}

export interface RetryResult { id: string; ok: boolean; result: string }

/** What `/integrations/hub` answers: every channel, the header's counts and, when asked about a project, what that project received. */
export interface HubResponse {
  channels: HubChannel[]
  failed_total: number
  summary?: { days: number; received: number; last_received_at: string | null }
  project?: HubProjectIntake | null
  /** The header's answer counted by the server over every channel; absent on an older server. */
  command?: HubCommand
}

export interface HubCommand {
  total: number; connected: number; receiving: number
  /** Null while nothing is connected: a service nobody linked has no readiness. */
  readiness: number | null
  waiting_owner: number; waiting_owner_keys: string[]
  issues: Array<{ key: string; status: HubStatus | null; failed: number }>
  issues_total: number
  received: number | null
}

export const hubQuery = {
  queryKey: ['integration-hub'] as const,
  queryFn: () => apiGet<HubResponse>('/integrations/hub', undefined, { timeout: 12_000 }),
  staleTime: 20_000,
  retry: 1,
}

/** The hub for one project: the same channels, with what that project received through each. */
export const hubQueryFor = (projectId: string | null) => ({
  ...hubQuery,
  queryKey: (projectId === null ? ['integration-hub'] : ['integration-hub', 'project', projectId]) as readonly unknown[],
  queryFn: () => apiGet<HubResponse>('/integrations/hub', projectId === null ? undefined : { project_id: projectId }, { timeout: 12_000 }),
})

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

/** Ask the connection itself, through the endpoint its own screen uses. True when it answered. */
export async function testConnection(channel: Pick<HubChannel, 'key' | 'test_via' | 'integration_id'>): Promise<boolean> {
  const path = channel.test_via === 'ads' ? `/ad-connections/${channel.key}/test` : channel.test_via === 'integration' && channel.integration_id ? `/integrations/${channel.integration_id}/test` : null

  if (path === null) return false

  const reply = await apiPost<{ ok?: boolean }>(path, {})

  return reply?.ok === true
}
