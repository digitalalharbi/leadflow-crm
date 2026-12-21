import { apiGet, apiPost } from '@/lib/api'

export const CAMPAIGN_PLATFORMS = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x', 'website', 'landing_page', 'google_sheets'] as const

export interface CampaignFilters { statuses: string[]; platforms: string[]; project_uuids: string[] }

export const CAMPAIGN_STATUSES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'] as const

export interface MessageCampaign {
  uuid: string
  name: string
  status: 'draft' | 'approved' | 'sending' | 'done' | 'cancelled'
  filters: Partial<CampaignFilters> | null
  template: { uuid: string; name: string } | null
  audience_count: number
  queued_count: number
  skipped_count: number
  approved_at: string | null
  finished_at: string | null
  created_at: string | null
  /** What became of this campaign's own emails; the counts come from the message log. */
  delivery: { pending: number; sent: number; delivered: number; read: number; failed: number }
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

export function approveCampaign(uuid: string, audienceCount: number) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/approve`, { audience_count: audienceCount })
}

export function cancelCampaign(uuid: string) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/cancel`)
}
