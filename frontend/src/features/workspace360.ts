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
  source: { family: string | null; campaign: { id: string; name: string; cost_per_opportunity: number | null } | null; ad: { id: string; name: string } | null }
  delay: { key: string; label: string } | null
  signals: string[]
  past_actions: WorkspaceAction[]
  upcoming_actions: WorkspaceAction[]
  next_action: { action: string; urgency: string; reason: string }
}

export function fetchLeadWorkspace(id: string) {
  return apiGet<LeadWorkspace>(`/leads/${id}/workspace`)
}

export interface CapacityRow {
  user: { id: string; name: string; role: string }
  open: number
  stalled: number
  overdue: number
  share: number | null
}

export interface Capacity {
  people: CapacityRow[]
  unassigned: number
  team: { open: number; median_open: number | null }
}

export function fetchCapacity() {
  return apiGet<Capacity>('/sales/capacity')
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

export interface PaceCell { count: number; href: string | null }
export interface PaceRow {
  kind: 'person' | 'team'
  id: string
  name: string
  received: PaceCell
  attempted: PaceCell
  reached: PaceCell
  won: PaceCell
  /** What the month's won goal asks of the days so far in the window; null when the person has no goal (never a miss). */
  expected_won: number | null
  pace: 'ahead' | 'behind' | null
}
export interface SalesPace { window: 'day' | 'week'; from: string; to: string; days: number; rows: PaceRow[] }

export function fetchSalesPace(window: 'day' | 'week') {
  return apiGet<SalesPace>(`/sales/pace?window=${window}`)
}

export function removeSalesGoal(id: string) {
  return apiDelete<unknown>(`/sales/goals/${id}`)
}

export interface StageDwellRow {
  stage: string
  left: { count: number; median_days: number } | null
  waiting: { count: number; median_days: number } | null
}

/** How long leads stay in each stage: the median of stays that ended, and of leads still waiting there now. */
export function fetchStageDwell() {
  return apiGet<{ stages: StageDwellRow[] }>('/pipeline/dwell').then((r) => r.stages)
}
