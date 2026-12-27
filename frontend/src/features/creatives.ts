import { useQuery } from '@tanstack/react-query'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import type { DraftView } from '@/features/agentChat'

export interface CreativeRow {
  id: string
  external_id?: string | null
  name: string
  status: 'active' | 'paused' | 'ended' | 'unknown'
  platform: string | null
  campaign: { id: string; name: string } | null
  ad_set: { id: string; name: string } | null
  on_platform: boolean
  creative: { external_id: string | null; format: string | null; headline: string | null; body: string | null; thumbnail_url: string | null } | null
  spend: number | null
  impressions: number | null
  clicks: number | null
  ctr: number | null
  leads: number
  qualified: number
  won: number
  lost?: number
  lost_reasons?: { key: string; label: string | null; count: number }[]
  /** Recorded deal values of the won leads. Absent (null) when those leads carry none, or when there is nothing to measure. */
  revenue: number | null
  /** Revenue minus this ad's spend (no product costs): absent whenever revenue or spend is. */
  profit?: number | null
  roas?: number | null
  /** Won leads that carry no recorded value: the revenue above does not include them. */
  won_unpriced?: number
  cpql: number | null
  fatigue: number | null
  drafts: number
}

export function useCreatives(days: number, platform: string) {
  return useQuery({
    queryKey: ['creatives', days, platform],
    queryFn: () => apiGet<{ creatives: CreativeRow[]; currency: string }>('/creatives', { days, platform: platform || undefined }),
  })
}

export function useDrafts(adId: string | null) {
  return useQuery({
    queryKey: ['creative-drafts', adId],
    queryFn: () => apiGet<{ drafts: DraftView[] }>(`/creatives/${adId}/drafts`).then((r) => r.drafts),
    enabled: adId !== null,
  })
}

export const generateDrafts = (adId: string, kind: DraftView['kind']) => apiPost<{ drafts: DraftView[] }>(`/creatives/${adId}/generate`, { kind })
export const writeDraft = (adId: string, kind: DraftView['kind'], items: string[]) => apiPost<{ draft: DraftView }>(`/creatives/${adId}/drafts`, { kind, items })
export const setDraftStatus = (id: string, status: 'used' | 'dismissed') => apiPatch<{ draft: DraftView }>(`/creative-drafts/${id}`, { status })
