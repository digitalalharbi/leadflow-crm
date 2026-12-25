import { apiDelete, apiGet, apiPut } from '@/lib/api'

export interface WorkspaceAction {
  kind: string
  at: string
  title: string
  detail?: string | null
  late?: boolean
}

/** One read for the customer's picture: how long in the stage, why late, what was done, what is next and why. */
export interface LeadWorkspace {
  stage: { status: string; entered_at: string; dwell_days: number; stalled: boolean }
  opportunity: { is_opportunity: boolean; value_minor: number | null; expected_value_minor: number | null }
  delay: { key: string; label: string } | null
  signals: string[]
  past_actions: WorkspaceAction[]
  upcoming_actions: WorkspaceAction[]
  next_action: { action: string; urgency: string; reason: string }
}

export function fetchLeadWorkspace(id: string) {
  return apiGet<LeadWorkspace>(`/leads/${id}/workspace`)
}

export type GoalMetric = 'won' | 'revenue'

export interface SalesGoal {
  id: string
  user: { id: string; name: string } | null
  period: string
  metric: GoalMetric
  target: number
  achieved: number
  percent: number
  remaining: number
  days_left: number | null
  needed_per_day: number | null
  on_pace: boolean | null
}

export function fetchSalesGoals() {
  return apiGet<{ goals: SalesGoal[] }>('/sales/goals').then((r) => r.goals)
}

export function setSalesGoal(payload: { period: string; metric: GoalMetric; target: number; user?: string }) {
  return apiPut<unknown>('/sales/goals', payload)
}

export function removeSalesGoal(id: string) {
  return apiDelete<unknown>(`/sales/goals/${id}`)
}
