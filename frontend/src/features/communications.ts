import { apiGet } from '@/lib/api'
import type { LeadMessage, LeadNote } from '@/types/api'

export type TimelineKind = 'all' | 'whatsapp' | 'email' | 'note'
export const TIMELINE_KINDS: TimelineKind[] = ['all', 'whatsapp', 'email', 'note']

export type TimelineItem =
  | { type: 'message'; at: string; message: LeadMessage }
  | { type: 'note'; at: string; note: LeadNote }

export interface Timeline {
  items: TimelineItem[]
  /** One number per chip, each the length of the list that chip opens. */
  counts: Record<TimelineKind, number>
  kind: TimelineKind
  meta: { page: number; per_page: number; total: number; has_more: boolean }
}

/** Everything said with one person — WhatsApp, email and the team's notes — newest first. */
export function fetchTimeline(leadId: string, kind: TimelineKind = 'all', page = 1) {
  return apiGet<Timeline>(`/leads/${leadId}/timeline`, { kind, page, per_page: 30 })
}

export type Capability = 'yes' | 'no' | 'conditional'
export type ChannelState = 'not_connected' | 'awaiting_credentials' | 'sandbox' | 'configured'

export interface ChannelStatus {
  whatsapp: {
    provider: string
    label: string
    official: boolean
    state: ChannelState
    can_send: boolean
    capabilities: Record<string, Capability>
    catalogue: Array<{ provider: string; label: string; official: boolean; capabilities: Record<string, Capability> }>
    templates: { active: number; approved: number }
  }
  email: { provider: string; state: Exclude<ChannelState, 'not_connected'>; can_send: boolean; replies_tracked: boolean }
  rules: {
    whatsapp_window_hours: number
    template_only_outside_window: boolean
    opt_out_respected: boolean
    per_lead_per_minute: number
    quiet_hours: { enabled: boolean; start: string | null; end: string | null }
  }
  approvals: { waiting: number }
}

/** Where WhatsApp and email stand for this workspace, and the rules every customer send meets. */
export function fetchChannels() {
  return apiGet<ChannelStatus>('/communications/channels')
}
