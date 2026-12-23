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
