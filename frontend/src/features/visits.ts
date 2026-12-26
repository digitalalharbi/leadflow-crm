import { ApiError, apiGet, apiGetPaginated, apiPatch, apiPost } from '@/lib/api'

export type VisitStatus = 'requested' | 'confirmed' | 'rescheduled' | 'completed' | 'no_show' | 'cancelled'
export type VisitOutcome = 'interested' | 'follow_up' | 'reservation' | 'lost'

export const VISIT_OUTCOMES: VisitOutcome[] = ['interested', 'follow_up', 'reservation', 'lost']

/** Which list of visits: asked for, coming up, done and waiting for a result, missed. */
export const VISIT_BUCKETS = ['requested', 'upcoming', 'needs_result', 'no_show'] as const
export type VisitBucket = (typeof VISIT_BUCKETS)[number]

export interface Visit {
  id: string
  status: VisitStatus
  source: 'rep' | 'customer' | 'automation'
  scheduled_at: string | null
  requested_at: string | null
  duration_minutes: number
  rescheduled_count: number
  outcome: VisitOutcome | null
  location: string | null
  moves: VisitStatus[]
  is_past: boolean
  lead?: { id: string; full_name: string; phone: string | null; status: string }
  project?: { id: string; name: string } | null
  property?: { id: string; title: string | null } | null
  assignee?: { id: string; name: string } | null
}

export function fetchVisits(bucket: VisitBucket, page = 1) {
  const query = bucket === 'no_show' ? { status: 'no_show' } : { bucket }

  return apiGetPaginated<Visit[]>('/appointments', { ...query, page, per_page: 20 })
}

/** One project's visits, soonest first. */
export function fetchProjectVisits(projectId: string) {
  return apiGetPaginated<Visit[]>('/appointments', { project_id: projectId, per_page: 50 })
}

/** What a booking collides with: the same person, the same unit, or a project already full in that window. */
export type VisitConflictKind = 'rep' | 'unit' | 'capacity'
export interface VisitConflict { kind: VisitConflictKind; appointment_id: string | null; at: string | null }

/** The collisions a 409 carries, or null when the error is something else. */
export function visitConflictsOf(error: unknown): VisitConflict[] | null {
  if (!(error instanceof ApiError) || error.status !== 409) return null
  const list = (error.errors as unknown as { conflicts?: VisitConflict[] } | null)?.conflicts

  return Array.isArray(list) && list.length > 0 ? list : null
}

export function moveVisit(id: string, payload: { to: VisitStatus; scheduled_at?: string; reason?: string; override_conflicts?: boolean }) {
  return apiPost<{ appointment: Visit }>(`/appointments/${id}/transition`, payload)
}

export function recordVisitOutcome(id: string, payload: { outcome: VisitOutcome; note?: string; lost_reason_id?: string }) {
  return apiPost<{ appointment: Visit }>(`/appointments/${id}/outcome`, payload)
}

export type ReservationStatus = 'pending' | 'confirmed' | 'cancelled' | 'expired' | 'converted'

export interface Reservation {
  id: string
  status: ReservationStatus
  amount: number | null
  expires_at: string | null
  reserved_at: string | null
  moves: ('confirm' | 'extend' | 'release' | 'cancel' | 'convert')[]
  lead?: { id: string; full_name: string; phone: string | null }
  project?: { id: string; name: string } | null
  property?: { id: string; title: string | null; price: number | null; status: string } | null
}

export function fetchReservations(bucket: 'open' | 'all', page = 1) {
  return apiGetPaginated<Reservation[]>('/reservations', { ...(bucket === 'open' ? { bucket: 'open' } : {}), page, per_page: 20 })
}

export function actOnReservation(id: string, action: 'confirm' | 'extend' | 'release' | 'cancel' | 'convert', payload: { reason?: string; deal_value?: number; days?: number } = {}) {
  return apiPost<{ reservation: Reservation }>(`/reservations/${id}/${action}`, payload)
}

/** The visits with a time inside a window of days, optionally one person's: what the calendar draws. */
export function fetchVisitsRange(from: string, to: string, assignee = '') {
  return apiGetPaginated<Visit[]>('/appointments', { from, to, assignee: assignee || undefined, per_page: 100 })
}

/** Hand a visit to somebody else. A busy diary answers 409 with what it collides with. */
export function assignVisit(id: string, assignedTo: string, overrideConflicts = false) {
  return apiPatch<{ appointment: Visit }>(`/appointments/${id}`, { assigned_to: assignedTo, override_conflicts: overrideConflicts || undefined })
}

/** A visit as the month grid draws it: its moment and status, nothing more. */
export interface CalendarVisit { id: string; at: string | null; status: VisitStatus }

/** The thin rows behind the month's chips: every visit with a time in a window of at most two months. */
export function fetchVisitsCalendar(from: string, to: string, assignee = '') {
  return apiGet<{ visits: CalendarVisit[]; truncated: boolean }>('/appointments/calendar', { from, to, assignee: assignee || undefined })
}

/** The kinds of visit that need a person first, in the order the server ranks them. */
export type VisitAttentionKind = 'unanswered' | 'no_result' | 'past_unclosed' | 'missed'

export interface VisitsSummary {
  /** Units held for a customer: all open ones, and the pending ones that lapse within a day. */
  holds?: { open: number; expiring: number }
  buckets: Record<VisitBucket, number>
  funnel: { asked: number; booked: number; held: number; reservation: number }
  /** Missed / (held + missed) over 90 days, counted on the server. Null when nothing was measured. */
  no_show_rate: number | null
  attention_total: number
  attention: Array<{ id: string; kind: VisitAttentionKind; hours: number; lead: { id: string; name: string } | null }>
}

/** Counted by the server over every visit this person may see, not over the loaded page. */
export function fetchVisitsSummary() {
  return apiGet<VisitsSummary>('/appointments/summary')
}

/** Visits held per person in a window, counted by the server over every visit the viewer may see (not the page the week view loaded). */
export interface VisitsLoad { people: Array<{ id: string; name: string; visits: number }>; unassigned: number; total: number }

export function fetchVisitsLoad(from: string, to: string) {
  return apiGet<VisitsLoad>('/appointments/load', { from, to })
}
