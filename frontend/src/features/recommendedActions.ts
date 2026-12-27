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
  scope_kind: ScopeKind | null
  scope_ref: string | null
  /** true: moved the right way, false: the wrong way, null: not measured or no stated direction. */
  improved: boolean | null
  baseline: number | null
  after: number | null
  measured_at: string | null
  created_at: string | null
  /** Where it came from: the finding's kind, how sure it was, the period and the counts it saw. Never an amount. Null when it came from no finding of this workspace. */
  why?: { source: string | null; confidence: 'high' | 'medium' | 'low' | null; period: { from: string; to: string } | null; evidence: { observed: number | null; expected: number | null; sample: number | null } | null; link: string | null } | null
}

export type ScopeKind = 'source' | 'campaign' | 'ad'

/** What a measurement can be about; the same words the server accepts. */
export const SCOPE_KINDS: ScopeKind[] = ['source', 'campaign', 'ad']

export type ActionStep = 'approve' | 'execute' | 'dismiss' | 'measure'

export function fetchRecommendedActions() {
  return apiGet<{ actions: RecommendedAction[] }>('/recommended-actions')
}

/** Take-up and the direction the figure moved after; `causal` is always false: it moved after, not necessarily because. */
export interface RecommendationImpact {
  causal: false
  proposed: number
  accepted: number
  executed: number
  dismissed: number
  acceptance_pct: number | null
  execution_pct: number | null
  measured: number
  moved_right: number
  unchanged: number
  moved_wrong: number
}

export function fetchRecommendationImpact() {
  return apiGet<{ impact: RecommendationImpact }>('/recommended-actions/impact')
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
  metric?: string | null
  scope_kind?: ScopeKind
  scope_ref?: string
}

/** A channel's recommended step becomes a decision on record; the server says who may approve it. */
export function proposeRecommendedAction(input: ProposedAction) {
  return apiPost<{ action: RecommendedAction }>('/recommended-actions', input)
}
