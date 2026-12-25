import type { Actor, Reason, ReasonKind } from '@/features/messaging'
import { apiGet } from '@/lib/api'
import type { LeadActivity, LeadMessage, LeadNote } from '@/types/api'

export type TimelineKind = 'all' | 'whatsapp' | 'email' | 'note' | 'action'
export const TIMELINE_KINDS: TimelineKind[] = ['all', 'whatsapp', 'email', 'note', 'action']

export type TimelineItem =
  | { type: 'message'; at: string; message: LeadMessage }
  | { type: 'note'; at: string; note: LeadNote }
  | { type: 'action'; at: string; activity: LeadActivity }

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

export type CentreTone = 'ok' | 'attention' | 'blocked'
export type CentreCardKey = 'waiting' | 'unassigned' | 'approvals' | 'placing' | 'failed' | 'campaigns' | 'reviews' | 'whatsapp' | 'email'
export type CentreActor = 'rep' | 'admin' | 'owner' | 'none'

/** One decision card: what happened (a code and a number), what is required and whose move it is, and where it is done. */
export interface CentreCard {
  key: CentreCardKey
  channel: 'all' | 'whatsapp' | 'email'
  tone: CentreTone
  /** The length of the list the card opens; null when it measures a state, not a list. */
  count: number | null
  happened: { code: string; n: number | null; minutes?: number | null }
  required: { code: string; actor: CentreActor } | null
  to: string
  /** Why messages did not leave, biggest first (the failed card only). */
  slices?: { group: Reason; kind: ReasonKind; actor: Actor; count: number }[]
  state?: string
  provider?: string | null
  replies_tracked?: boolean
}

export interface Centre { cards: CentreCard[]; attention: number }

/** What the communications centre asks of this person, from the server, each number the length of the list behind it. */
export function fetchCentre() {
  return apiGet<Centre>('/communications/centre')
}

/** What became of one channel's messages. A stage nothing reported is null: unknown, never zero. */
export interface ChannelFunnel {
  channel: 'whatsapp' | 'email'
  days: number
  total: number
  stages: { accepted: number; delivered: number | null; read: number | null; answered: number }
  people: { reached: number; answered: number }
  failed: number
  pending: number
  unknown: number
}

export function fetchChannelFunnel(channel: 'whatsapp' | 'email', days: 7 | 30 | 90 = 30) {
  return apiGet<ChannelFunnel>(`/communications/funnel?channel=${channel}&days=${days}`)
}
