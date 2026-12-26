import { apiGet, apiPatch, apiPost } from '@/lib/api'

export type BulkAction = 'read' | 'unread' | 'snooze' | 'close' | 'reopen' | 'assign'

export interface BulkResult { done: number; skipped: { id: string; reason: 'not_found' | 'forbidden' }[] }

/** The same actions as one conversation, over many; what could not be done comes back by id with its reason. */
export function bulkInbox(payload: { action: BulkAction; ids: string[]; until?: string; assigned_to?: string | null }) {
  return apiPost<BulkResult>('/inbox/bulk', payload)
}

export const AUTO_KINDS = ['first_reply', 'out_of_hours'] as const
export type AutoKind = (typeof AUTO_KINDS)[number]
export type AutoChannel = 'whatsapp' | 'email'

export interface AutoReplyRule { enabled: boolean; template_id: string | null; template_name: string | null }

export interface AutoReplySettings {
  respect_quiet_hours: boolean
  rules: Record<AutoKind, Record<AutoChannel, AutoReplyRule>>
  working_hours: { configured: boolean; days: number[] | null; start: string | null; end: string | null }
  quiet_hours: { enabled: boolean; start: string; end: string }
  /** What it did in the last week. A status with nothing to count is null: a dash, never a made-up zero. */
  last_7_days: { sent: number | null; waiting: number | null; stopped: number | null; skipped: number | null }
}

export function fetchAutoReplies() {
  return apiGet<AutoReplySettings>('/settings/inbox-auto-replies')
}

export function saveAutoReplies(payload: {
  respect_quiet_hours?: boolean
  rules?: Partial<Record<AutoKind, Partial<Record<AutoChannel, { enabled?: boolean; template_id?: string | null }>>>>
}) {
  return apiPatch<AutoReplySettings>('/settings/inbox-auto-replies', payload)
}

/* ------------------------------------------------------------- the board */

export type InboxChannel = 'whatsapp' | 'email'
export type SlaState = 'ok' | 'due_soon' | 'breached'

/** How long the customer has waited against the team's own target. Null when nobody owes them an answer. */
export interface InboxSla { state: SlaState; target_minutes: number; deadline: string; minutes_left: number }

export interface InboxItem {
  lead: { id: string; full_name: string | null }
  owner: string | null
  owner_id: string | null
  stage: import('@/types/api').LeadStatus | null
  qualification: import('@/types/api').QualificationStatus | null
  unread: boolean
  snoozed_until: string | null
  closed: boolean
  channel: InboxChannel | null
  direction: 'inbound' | 'outbound' | null
  automated?: boolean
  awaiting_reply: boolean
  sla: InboxSla | null
  /** What to do with this person next and why, decided by the server (the same answer the lead page gives). */
  next_action?: { action: string; urgency: string; reason: string } | null
  preview: string | null
  at: string | null
}

export type ShowKey = 'awaiting' | 'soon' | 'late' | 'unread' | 'all'
export type WhereKey = 'open' | 'snoozed' | 'closed'
export type ChannelKey = 'all' | InboxChannel
export type WhoKey = 'all' | 'mine' | 'unassigned'

export type PeriodKey = '' | '7' | '30' | '90'

export interface InboxSelection { show: ShowKey; where: WhereKey; channel: ChannelKey; who: WhoKey; search: string; /** A project's id, or '' for all. */ project?: string; period?: PeriodKey; /** A colleague's id, or '' for the whole team. */ owner?: string }

/** One number per chip, each the length of the list that chip opens with the other rows as chosen. */
export interface InboxCounts {
  show: Record<ShowKey, number>
  where: Record<WhereKey, number>
  channel: Record<ChannelKey, number>
  who: Record<WhoKey, number>
  /** Who owns what this person may see, with a count each. Empty for a rep. */
  owners?: { id: string; name: string; n: number }[]
  /** Messages an assistant or a rule proposed that wait for a manager's yes; 0 when nothing waits or the person decides nothing. */
  approvals?: number
}

/** The query both the list and the counts speak, so a chip and its list can never read different filters. */
export function inboxParams(s: InboxSelection) {
  return {
    awaiting: s.show === 'awaiting' ? 1 : undefined,
    soon: s.show === 'soon' ? 1 : undefined,
    late: s.show === 'late' ? 1 : undefined,
    unread: s.show === 'unread' ? 1 : undefined,
    state: s.where === 'open' ? undefined : s.where,
    channel: s.channel === 'all' ? undefined : s.channel,
    mine: s.who === 'mine' ? 1 : undefined,
    unassigned: s.who === 'unassigned' ? 1 : undefined,
    search: s.search.trim() || undefined,
    project: s.project || undefined,
    period: s.period || undefined,
    owner: s.owner || undefined,
  }
}

export function fetchInboxCounts(s: InboxSelection) {
  return apiGet<InboxCounts>('/inbox/counts', inboxParams(s))
}

/** The draft as the customer would read it, and the placeholders that had nothing to fill them. */
export function previewDraft(leadId: string, body: string) {
  return apiPost<{ body: string; dropped: string[] }>(`/leads/${leadId}/messages/preview`, { body })
}

/* ------------------------------------------------- replies waiting to be placed */

export interface WaitingOpportunity { id: string; name: string; project: string | null; status: string | null; owner: string | null }
export interface WaitingMessage { id: string; received_at: string | null; text: string | null; message_type: string | null; opportunities: WaitingOpportunity[] }

/** WhatsApp messages that fit several of one person's opportunities with nothing saying which: a manager places each. */
export function fetchWaitingMessages() {
  return apiGet<{ items: WaitingMessage[]; count: number }>('/inbox/needs-assignment')
}

export function placeWaitingMessage(id: string, leadId: string) {
  return apiPost<{ assigned: boolean }>(`/inbox/needs-assignment/${id}/assign`, { lead_id: leadId })
}
