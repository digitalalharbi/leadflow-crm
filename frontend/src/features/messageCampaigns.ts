import { apiGet, apiPost } from '@/lib/api'

export const CAMPAIGN_STATUSES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'] as const

export interface MessageCampaign {
  uuid: string
  name: string
  status: 'draft' | 'approved' | 'sending' | 'done' | 'cancelled'
  filters: { statuses?: string[] } | null
  template: { uuid: string; name: string } | null
  audience_count: number
  queued_count: number
  skipped_count: number
  approved_at: string | null
  finished_at: string | null
  created_at: string | null
}

export function fetchCampaigns() {
  return apiGet<{ campaigns: MessageCampaign[] }>('/message-campaigns')
}

export function previewAudience(statuses: string[]) {
  return apiPost<{ count: number; capped: boolean }>('/message-campaigns/audience', { filters: { statuses } })
}

export function createCampaign(input: { name: string; template_uuid: string; statuses: string[] }) {
  return apiPost<{ campaign: MessageCampaign }>('/message-campaigns', { name: input.name, template_uuid: input.template_uuid, filters: { statuses: input.statuses } })
}

export function approveCampaign(uuid: string, audienceCount: number) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/approve`, { audience_count: audienceCount })
}

export function cancelCampaign(uuid: string) {
  return apiPost<{ campaign: MessageCampaign }>(`/message-campaigns/${uuid}/cancel`)
}
