import { apiGet, apiPost, apiPut } from '@/lib/api'
import type { FailureGroup } from '@/features/messaging'

export const CAMPAIGN_PLATFORMS = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x', 'website', 'landing_page', 'google_sheets'] as const

export interface CampaignFilters { statuses: string[]; platforms: string[]; project_uuids: string[] }

export const CAMPAIGN_STATUSES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'] as const

export interface MessageCampaign {
  uuid: string
  name: string
  status: 'draft' | 'approved' | 'scheduled' | 'sending' | 'done' | 'cancelled' | 'failed'
  filters: Partial<CampaignFilters> | null
  template: { uuid: string; name: string } | null
  audience_count: number
  queued_count: number
  skipped_count: number
  approved_at: string | null
  scheduled_at: string | null
  finished_at: string | null
  created_at: string | null
  /** What became of this campaign's own emails; the counts come from the message log. */
  delivery: { pending: number; sent: number; delivered: number; read: number; failed: number }
  /** Follow-ups: after the delay, who has not answered is offered the next template as a draft that waits for approval. */
  steps?: CampaignStep[]
  /** Opens and clicks are null while nothing records them: unknown, never zero. */
  engagement?: { tracked: boolean; opened: number | null; clicked: number | null }
}

export interface CampaignStep { uuid: string; position: number; delay_hours: number; template: { uuid: string; name: string } | null; state: 'waiting' | 'drafted' | 'skipped' }
export const STEP_DELAYS = [24, 48, 72, 168] as const
export const MAX_STEPS = 3

/** Replaces the follow-ups of a campaign. Saving sends nothing: each one writes a draft when due, and a person approves it. */
export function saveCampaignSteps(uuid: string, steps: { template_uuid: string; delay_hours: number }[]) {
  return apiPut<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/steps`, { steps })
}

export function fetchCampaigns() {
  return apiGet<{ campaigns: MessageCampaign[] }>('/message-campaigns')
}

export function previewAudience(filters: CampaignFilters) {
  return apiPost<{ count: number; capped: boolean }>('/message-campaigns/audience', { filters })
}

export function createCampaign(input: { name: string; template_uuid: string; filters: CampaignFilters }) {
  return apiPost<{ campaign: MessageCampaign }>('/message-campaigns', { name: input.name, template_uuid: input.template_uuid, filters: input.filters })
}

export type StartChoice = 'now' | 'evening' | 'morning' | 'pick'

/** The moment a start choice means, or null for right away. 'evening' is today 18:00 and 'morning' is tomorrow 09:00, in the person's own time. */
export function startAt(choice: StartChoice, picked: string, now: Date = new Date()): Date | null {
  if (choice === 'evening') return new Date(now.getFullYear(), now.getMonth(), now.getDate(), 18, 0, 0)
  if (choice === 'morning') return new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 9, 0, 0)
  if (choice === 'pick' && picked) return new Date(picked)
  return null
}

export function approveCampaign(uuid: string, audienceCount: number, startsAt: Date | null = null) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/approve`, startsAt ? { audience_count: audienceCount, starts_at: startsAt.toISOString() } : { audience_count: audienceCount })
}

export function cancelCampaign(uuid: string) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/cancel`)
}

/** What became of one campaign's emails. `delivered` and `read` are null where nothing reported them: unknown, never zero. */
export interface CampaignReport {
  total: number
  pending: number
  sent: number
  delivered: number
  read: number
  failed: number
  bounced: number
  failures: FailureGroup[]
  sources: { platform: string; count: number; failed: number }[]
  /** How many failed people can still be written to; null while the campaign has not finished. */
  resendable: number | null
}

export function fetchCampaignReport(uuid: string) {
  return apiGet<{ report: CampaignReport }>(`/message-campaigns/${uuid}/report`).then((r) => r.report)
}

/** Writes a draft for the failed people. It sends nothing: the draft waits for the same approval as any campaign. */
export function resendFailed(uuid: string) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/resend-failed`)
}
