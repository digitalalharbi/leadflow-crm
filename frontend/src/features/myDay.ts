import { apiGet } from '@/lib/api'

/** The five kinds of work in a person's day, most urgent first: the order the queue is worked in. */
export const DAY_KINDS = ['first_contact', 'reply', 'appointment', 'overdue', 'today'] as const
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
}

export interface MyDayBoard {
  items: DayItem[]
  counts: Record<DayKind, number> & { total: number }
  truncated: boolean
  /** Worked out in the workspace's clock by the server, so the phone's timezone never decides what "tonight" is. */
  snooze: { hour: string; tonight: string; tomorrow: string }
  generated_at: string
}

export type TeamHealth = 'ok' | 'watch' | 'late'

export interface TeamRep {
  id: string
  name: string
  open: number
  late: number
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

export const fetchMyDay = () => apiGet<MyDayBoard>('/my-day')
export const fetchTeamDay = () => apiGet<TeamBoard>('/my-day/team')

/**
 * Where each team number opens: the Leads list under the same named rule the server counted with
 * (late is "needs a person": first contact overdue or a promise past due).
 */
export function teamLink(repId: string, metric: 'open' | 'late' | 'no_touch' | 'waiting'): string {
  const base = `/leads?assigned_to=${repId}`

  return {
    open: `${base}&open=1`,
    late: `${base}&view=needs_follow_up`,
    no_touch: `${base}&view=uncontacted`,
    waiting: `${base}&view=reply_waiting`,
  }[metric]
}
