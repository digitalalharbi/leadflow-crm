import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'
import { can, useAuth } from '@/stores/auth'

/** native: the platform's own id; the rest say why a step is absent. An absent step is a dash, never a zero. */
export type StepState = 'native' | 'unavailable' | 'needs_connection' | 'missing'
export type HierLevel = 'account' | 'campaign' | 'ad_set' | 'ad' | 'content' | 'form'

export interface HierRow {
  level: HierLevel
  id: string | null
  name: string | null
  state: StepState
  leads: number
  registrations: number | null
  duplicates: number | null
  /** The list the number opens: its length is `leads`. */
  href: string
  /** The funnel's steps of this row (asked with `quality`); each equals the list its filter opens. */
  quality?: Record<'contacted' | 'qualified' | 'opportunities' | 'visits' | 'reservations' | 'won' | 'lost', number> | null
}

export interface KpiCell { value: number | null; reason: string | null; currency?: string | null }
export interface LostReasonPart { key: string; label: string | null; count: number }
export interface LastOutcomePart { outcome: string; count: number }
/** A split of the same leads the row counts: the reasons add up to `kpis.lost`; no second number, no new registry key. */
export interface AdBreakdown { lost_reasons: LostReasonPart[]; last_outcomes: LastOutcomePart[] }
export interface AdKpiRow { id: string; external_id: string | null; name: string; level: string; kpis: Record<string, KpiCell>; breakdown?: AdBreakdown }

export interface AttributionPart { count: number; href: string }
export interface AdAttribution { unique: AttributionPart; registrations: number | null; duplicates: number | null; classes: Record<'verified' | 'inferred' | 'unattributed' | 'none', AttributionPart> }

export interface DiscoverySource { source: string; family: string; leads: number; qualified: number; qualified_share: number | null; workspace_share: number | null; lost: number; href: string }
export interface PlatformClaim { platform: string; ads: number; claimed: number | null; received: number }
export interface DiscoveryContent {
  creative_id: string; name: string | null; format: string | null; ads: number; leads: number; qualified: number; fatigue: number | null; fatigue_reason: string | null; href: string
  /** The content's leads by how sure the attribution is; the parts add up to `leads` and each opens its list. */
  attribution?: AdAttribution['classes']
  /** Each platform's own claim beside what we received through its ads; null claim = the platform sent none. Never merged across platforms. */
  by_platform?: PlatformClaim[]
  /** A dynamic multi-asset ad's separate asset claims: not stored, so a dash with its reason. */
  asset_claims?: { value: number | null; reason: string | null }
}
export interface OriginPart { count: number; classes: string[]; href: string }
export interface Discovery {
  unqualified_sources: DiscoverySource[]
  content: DiscoveryContent[]
  origin_split: { total: number; attributed: OriginPart; direct: OriginPart; unknown: OriginPart }
  /** Present only when the comparison was asked for; the split of the window before, or null when it had no leads. */
  previous?: { origin_split: { attributed: number; direct: number; unknown: number; total: number } | null }
}

const useCan = () => can.has(useAuth((s) => s.user), 'campaigns.view')

export function useAdHierarchy(level: HierLevel, hier: Record<string, string>, period?: { from: string; to: string }) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-hierarchy', level, hier, period ?? null],
    queryFn: () => apiGet<{ rows: HierRow[] }>('/ad-hierarchy', { level, hier, ...(period ? { date_from: period.from, date_to: period.to, quality: 1 } : {}) }).then((r) => r.rows),
    enabled: allowed,
  })
}

export function useAdKpis(level: 'campaign' | 'ad_set' | 'ad', from: string, to: string, platform?: string, breakdown = false, enabled = true) {
  const allowed = useCan() && enabled

  return useQuery({
    queryKey: ['ad-kpis', level, from, to, platform ?? '', breakdown],
    queryFn: () => apiGet<{ rows: AdKpiRow[] }>('/ad-kpis', { level, from, to, platform: platform || undefined, breakdown: breakdown ? 1 : undefined }).then((r) => r.rows),
    enabled: allowed,
  })
}

/** How sure the attribution of one ad's leads is; the parts add up to the unique leads and each opens its own list. */
export function useAdAttribution(source: string, ad: string, from: string, to: string) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-attribution', source, ad, from, to],
    queryFn: () => apiGet<{ attribution: AdAttribution }>('/ad-attribution', { source, ad, from, to }).then((r) => r.attribution),
    enabled: allowed && source !== '' && ad !== '',
  })
}

export function useAdDiscovery(days: number, compare = false) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-discovery', days, compare],
    queryFn: () => apiGet<Discovery>('/ad-discovery', { days, compare: compare ? 1 : undefined }),
    enabled: allowed,
  })
}

export interface TraitRow { value: string; ads: number; leads: number; qualified: number; qualified_rate: number | null; href: string }
export type TraitKey = 'format' | 'cta' | 'length'
export type ContentTraits = Record<TraitKey, TraitRow[]>

/** Content compared by what is stored about it only: format, call to action, text length. */
export function useAdContentTraits(days: number) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-content-compare', days],
    queryFn: () => apiGet<{ traits: ContentTraits }>('/ad-content-compare', { days }).then((r) => r.traits),
    enabled: allowed,
  })
}

export type MetricState = 'stored' | 'available_not_stored' | 'not_provided'
export interface AdDetailData {
  id: string
  name: string
  status: string
  platform: string
  campaign: { id: string | null; name: string; objective: string | null; status: string }
  ad_set: { id: string | null; name: string; daily_budget: number | null } | null
  account: { id: string | null; name: string | null } | null
  preview: { format: string | null; headline: string | null; body: string | null; call_to_action: string | null; media_url: string | null; thumbnail_url: string | null } | null
  budget: { daily: number | null; lifetime: number | null; currency: string | null; spent_to_date: number | null; remaining: number | null }
  schedule: { starts_at: string | null; ends_at: string | null }
  daily: { date: string; spend: number | null; impressions: number | null; clicks: number | null; currency: string | null }[]
  availability: Record<string, { api: 'api' | 'partial' | 'no'; stored: boolean; state: MetricState }>
  availability_basis: string
}

/** The synced ad behind a platform id. A 404 means no ad account has synced it (or it is another workspace's): the page then shows no preview, not an error. */
export function useAdDetail(source: string, ad: string) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-detail', source, ad],
    queryFn: () => apiGet<{ ad: AdDetailData }>('/ad-detail', { source, ad }).then((r) => r.ad),
    enabled: allowed,
    retry: false,
  })
}
