import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'
import { can, useAuth } from '@/stores/auth'

export interface Kpi {
  key: string
  label: string
  /** The definition in a few words; shown as a tooltip, never as a line of text. */
  formula: string
  source: string
  /** The real list; the count is the length of what it opens. */
  href: string
  count: number
}

export function fetchKpis() {
  return apiGet<{ kpis: Kpi[] }>('/kpis')
}

/**
 * Every figure's definition by rule key, from the server's one registry. Empty until it loads; a card then simply has no tooltip.
 * The registry is an analytics route on the server, so it is asked for only by someone who holds that permission: a partner
 * window (client, broker) or a role without analytics never sends a request that would be refused.
 */
export function useKpis(enabled = true): Record<string, Kpi> {
  const user = useAuth((s) => s.user)
  const q = useQuery({ queryKey: ['kpis'], queryFn: fetchKpis, staleTime: 5 * 60_000, enabled: enabled && can.has(user, 'analytics.view') })

  return Object.fromEntries((q.data?.kpis ?? []).map((k) => [k.key, k]))
}
