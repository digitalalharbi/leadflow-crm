import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

export type PathStepKey = 'leads' | 'qualified' | 'interested' | 'opportunity' | 'visit' | 'reservation' | 'won'

/** `GET /ad-hierarchy/path`: what one branch of the ad hierarchy became. Every `count` is the length of the list its `href` opens. */
export interface SourcePath {
  branch: Record<string, string>
  steps: { key: PathStepKey; count: number; href: string }[]
  lost: { count: number; href: string }
  /** Recorded deal values of the won leads; null (a dash) when none carries a value. Never zero by default. */
  revenue: number | null
  /** Won leads with no recorded value, so a total is never read as complete when it is not. */
  won_unpriced: number
}

export function useSourcePath(branch: Record<string, string>, range: { date_from?: string; date_to?: string } = {}) {
  return useQuery({
    queryKey: ['source-path', branch, range],
    queryFn: () => apiGet<SourcePath>('/ad-hierarchy/path', { hier: branch, ...range }),
    enabled: Object.keys(branch).length > 0,
  })
}
