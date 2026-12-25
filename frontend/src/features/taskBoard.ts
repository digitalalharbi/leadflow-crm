import { apiGet, apiPatch, apiPost } from '@/lib/api'

export type Urgency = 'overdue' | 'today' | 'upcoming'
export type PostponeKey = 'hour' | 'tomorrow' | 'three' | 'week'

export interface BoardItem {
  kind: 'follow_up' | 'task'
  id: string
  bucket: Urgency
  title: string | null
  note: string | null
  priority: 'low' | 'normal' | 'high' | 'urgent' | null
  due_at: string | null
  /** Ranked first by the server: a hot customer's call, or a task that is urgent or high. */
  hot?: boolean
  lead: { id: string; name: string; phone: string | null; whatsapp: string | null; temperature: string | null } | null
  assignee: { id: string; name: string } | null
}

export interface BoardLoad { id: string; name: string; overdue: number; today: number; upcoming: number }

/** Counted by the server over every item this person may see, not over the cards on screen. A figure with nothing to measure is null. */
export interface BoardSummary {
  oldest_overdue_hours: number | null
  hot_overdue: number
  done_7d: number
  on_time_pct: number | null
}

export interface Board {
  summary?: BoardSummary
  counts: Record<Urgency, number>
  more: Record<Urgency, boolean>
  items: BoardItem[]
  /** Only for someone who sees every lead; null for a rep. */
  load: BoardLoad[] | null
}

/** `expand` names the lanes opened in full, so a lane's count and the cards behind it stay equal. */
export const fetchBoard = (assignee?: string, expand: Urgency[] = []) => {
  const params: Record<string, unknown> = {}
  if (assignee) params.assignee = assignee
  if (expand.length > 0) params.expand = expand

  return apiGet<Board>('/tasks/board', Object.keys(params).length > 0 ? params : undefined)
}

/** Marking done goes through the endpoint each kind already has: no second place that completes work. */
export const doneItem = (item: Pick<BoardItem, 'kind' | 'id'>) =>
  item.kind === 'follow_up' ? apiPost(`/follow-ups/${item.id}/complete`, {}) : apiPatch(`/tasks/${item.id}`, { status: 'done' })

/** Only a follow-up carries a reason on the server (a snooze with one is a decision, without one a slip); a task keeps its plain move. */
export const postponeItem = (item: Pick<BoardItem, 'kind' | 'id'>, dueAt: string, reason?: string) =>
  apiPatch(item.kind === 'follow_up' ? `/follow-ups/${item.id}` : `/tasks/${item.id}`, item.kind === 'follow_up' && reason ? { due_at: dueAt, reason } : { due_at: dueAt })

/**
 * The new due time for a one-tap postpone, as an ISO instant. Later days land mid-morning: a reminder due at the minute
 * it was moved is one nobody can act on.
 */
export function postponeTo(key: PostponeKey, from: Date = new Date()): string {
  const d = new Date(from)

  if (key === 'hour') {
    d.setHours(d.getHours() + 1)
  } else {
    d.setDate(d.getDate() + (key === 'tomorrow' ? 1 : key === 'three' ? 3 : 7))
    d.setHours(10, 0, 0, 0)
  }

  return d.toISOString()
}

/** A number for a card or chip; a dash when it is not known yet (never a made-up 0). */
export const countText = (n: number | undefined): string => (n === undefined ? '—' : String(n))
