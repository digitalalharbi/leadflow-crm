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
}

export interface KpiCell { value: number | null; reason: string | null; currency?: string | null }
export interface AdKpiRow { id: string; external_id: string | null; name: string; level: string; kpis: Record<string, KpiCell> }

export interface DiscoverySource { source: string; family: string; leads: number; qualified: number; qualified_share: number | null; workspace_share: number | null; lost: number; href: string }
export interface DiscoveryContent { creative_id: string; name: string | null; format: string | null; ads: number; leads: number; qualified: number; fatigue: number | null; fatigue_reason: string | null; href: string }
export interface OriginPart { count: number; classes: string[]; href: string }
export interface Discovery {
  unqualified_sources: DiscoverySource[]
  content: DiscoveryContent[]
  origin_split: { total: number; attributed: OriginPart; direct: OriginPart; unknown: OriginPart }
}

const useCan = () => can.has(useAuth((s) => s.user), 'campaigns.view')

export function useAdHierarchy(level: HierLevel, hier: Record<string, string>) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-hierarchy', level, hier],
    queryFn: () => apiGet<{ rows: HierRow[] }>('/ad-hierarchy', { level, hier }).then((r) => r.rows),
    enabled: allowed,
  })
}

export function useAdKpis(level: 'campaign' | 'ad_set' | 'ad', from: string, to: string, platform?: string) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-kpis', level, from, to, platform ?? ''],
    queryFn: () => apiGet<{ rows: AdKpiRow[] }>('/ad-kpis', { level, from, to, platform: platform || undefined }).then((r) => r.rows),
    enabled: allowed,
  })
}

export function useAdDiscovery(days: number) {
  const allowed = useCan()

  return useQuery({
    queryKey: ['ad-discovery', days],
    queryFn: () => apiGet<Discovery>('/ad-discovery', { days }),
    enabled: allowed,
  })
}
