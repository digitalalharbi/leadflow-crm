import { apiGet, apiPost } from '@/lib/api'

/**
 * The lists in a person's day, in chip order. `sla_breached` is a tag on a first contact that ran past its clock, not a
 * place a lead lives; every other kind is what a row can be, most urgent first.
 */
export const DAY_KINDS = ['sla_breached', 'first_contact', 'reply', 'ready', 'appointment', 'overdue', 'today', 'unassigned'] as const
export type DayKind = (typeof DAY_KINDS)[number]

export interface DaySla {
  kind: 'first_contact' | 'interest'
  deadline: string
  minutes_left: number
  state: 'ok' | 'due_soon' | 'breached' | 'done'
  /** The lead's own target in minutes and where it comes from, for a first-contact clock. */
  target_minutes?: number
  basis?: 'workspace' | 'project' | 'source' | 'priority'
}

/** The WhatsApp wording the running contact sequence offers; the footer is always the last line. */
export interface DayMessage { text: string; footer: string; full: string }

export interface DayItem {
  id: string
  name: string
  phone: string | null
  whatsapp: string | null
  city: string | null
  status: string | null
  temperature: string | null
  kind: DayKind
  kinds: DayKind[]
  sla: DaySla | null
  message?: DayMessage | null
  waiting_since: string | null
  due_at: string | null
  follow_up_id: string | null
  appointment_at: string | null
  project?: { id: string; name: string } | null
  priority?: boolean
  /** Why distribution left it with nobody (kind `unassigned` only). */
  unassigned_reason?: 'manual' | 'no_project_member' | 'at_capacity' | 'nobody_available' | null
  can_claim?: boolean
}

export interface MyDayBoard {
  items: DayItem[]
  counts: Record<DayKind, number> & { total: number }
  truncated: boolean
  /** Worked out in the workspace's clock by the server, so the phone's timezone never decides what "tonight" is. */
  snooze: { hour: string; tonight: string; tomorrow: string }
  filters?: { project: string | null; priority: boolean; owner: string | null }
  generated_at: string
}

export type TeamHealth = 'ok' | 'watch' | 'late'

export interface TeamRep {
  id: string
  name: string
  open: number
  late: number
  /** Of those, the first contacts past their own deadline: the same number as the «يومي» chip. */
  breached?: number
  no_touch: number
  waiting: number
  due_later_today: number
  health: TeamHealth
}

export interface TeamBoard {
  reps: TeamRep[]
  idle: number
  unassigned: number
  totals: { open: number; late: number; no_touch: number; waiting: number }
  generated_at: string
}

export interface DayFilters { project?: string; owner?: string; priority?: boolean }

export const fetchMyDay = (filters: DayFilters = {}) =>
  apiGet<MyDayBoard>('/my-day', { project: filters.project || undefined, owner: filters.owner || undefined, priority: filters.priority ? 1 : undefined })

/** Why a follow-up is put off. */
export const SNOOZE_REASONS = ['asked_later', 'no_answer', 'waiting_docs', 'busy', 'other'] as const
export type SnoozeReason = (typeof SNOOZE_REASONS)[number]

export interface DistributeResult { assigned: number; left: number; reasons: Record<string, number>; truncated: boolean }

/** A manager hands out what nobody owns, by the workspace's own strategy. */
export const distributeUnassigned = () => apiPost<DistributeResult>('/leads/unassigned/distribute')

/** A person takes a lead nobody owns. */
export const claimLead = (leadId: string) => apiPost(`/leads/${leadId}/claim`)
export const fetchTeamDay = () => apiGet<TeamBoard>('/my-day/team')

/**
 * Where each team number opens: the Leads list under the same named rule the server counted with
 * (late is "needs a person": first contact overdue or a promise past due).
 */
export function teamLink(repId: string, metric: 'open' | 'late' | 'no_touch' | 'waiting'): string {
  const base = `/leads?assigned_to=${repId}`

  return {
    open: `${base}&open=1`,
    late: `${base}&late=1`,
    no_touch: `${base}&view=uncontacted`,
    waiting: `${base}&view=reply_waiting`,
  }[metric]
}

/** One customer in «الأخطر الآن». The server ranks them over every lead the person may see. */
export interface RiskItem {
  id: string
  name: string | null
  phone: string | null
  whatsapp: string | null
  project: { id: string; name: string } | null
  status: string | null
  temperature: string | null
  priority: boolean
  /** The first contact ran past the lead's own deadline. */
  breached: boolean
  /** The promised follow-up that passed (null for a lead whose only fault is the missed first contact). */
  due_at: string | null
}

export interface RiskBoard {
  items: RiskItem[]
  /** Every late lead the person may see: the number `/leads?late=1` opens. */
  total: number
  breached: number
  generated_at: string
}

export const fetchRisk = (limit = 3) => apiGet<RiskBoard>('/my-day/risk', { limit })

/** What a manager owes the team, counted by the server over everything they may see. */
export interface TeamDecisionsData {
  late_follow_ups: { total: number; automated: number; oldest_days: number | null; worst_rep: { id: string; name: string; late: number } | null; by_rep: Array<{ id: string; name: string; late: number }> }
  idle_reps: { reps: Array<{ id: string; name: string; open: number }>; open_leads: number; rep_count: number; candidates: Array<{ id: string; name: string }> }
  qualification: { open: number; unassessed: number; qualified: number }
  can_change_rules: boolean
}

export function fetchTeamHealth() {
  return apiGet<TeamDecisionsData>('/my-day/health')
}

export function closeAutomatedFollowUps(olderThanDays: number) {
  return apiPost<{ closed: number; remaining: number }>('/my-day/health/close-automated', { confirm: true, older_than_days: olderThanDays })
}

export function reassignIdleLeads(to: string) {
  return apiPost<{ moved: number; skipped: number; remaining: number }>('/my-day/health/reassign-idle', { confirm: true, to })
}
