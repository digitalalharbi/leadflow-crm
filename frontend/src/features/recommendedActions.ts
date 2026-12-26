import { apiGet, apiPost } from '@/lib/api'

export type ActionStatus = 'proposed' | 'approved' | 'executed' | 'dismissed'

export interface RecommendedAction {
  id: string
  signal_kind: 'anomaly' | 'insight' | 'recommendation' | 'agent'
  signal_ref: string | null
  reason: string
  action: string
  sensitive: boolean
  owner_role: string | null
  owner_user_id: number | null
  status: ActionStatus
  /** Null for an action about a channel: it moves no lead count, so nothing is measured for it. */
  metric: string | null
  baseline: number | null
  after: number | null
  measured_at: string | null
  created_at: string | null
}

export type ActionStep = 'approve' | 'execute' | 'dismiss' | 'measure'

export function fetchRecommendedActions() {
  return apiGet<{ actions: RecommendedAction[] }>('/recommended-actions')
}

export function proposeRecommendedAction(payload: { signal_kind: RecommendedAction['signal_kind']; signal_ref: string; reason: string; action: string; metric: string; owner_role?: string }) {
  return apiPost<{ action: RecommendedAction }>('/recommended-actions', payload)
}

export function stepRecommendedAction(id: string, step: ActionStep) {
  return apiPost<{ action: RecommendedAction }>(`/recommended-actions/${id}/${step}`)
}

/** The step a status allows next, and the one that closes it. */
export const NEXT_STEP: Record<ActionStatus, ActionStep | null> = { proposed: 'approve', approved: 'execute', executed: 'measure', dismissed: null }

export interface ProposedAction {
  signal_kind: RecommendedAction['signal_kind']
  signal_ref: string
  reason: string
  action: string
  owner_role?: string | null
}

/** A channel's recommended step becomes a decision on record; the server says who may approve it. */
export function proposeRecommendedAction(input: ProposedAction) {
  return apiPost<{ action: RecommendedAction }>('/recommended-actions', input)
}
