import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

/** `previous` is present only when the report compares: the count a period earlier, or null (shown as a dash) when nothing carried the value then. */
export interface BreakdownRow { value: string | null; /** A person's or an ad's name, when the value is its id; only the workspace's own screen gets it. */ label?: string | null; count?: number; share?: number | null; href?: string | null; previous?: number | null }
export interface BreakdownDimension { key: string; label: string | null; kind: 'column' | 'field' | 'record' }
export interface BreakdownData { dimension: string; total: number; rows: BreakdownRow[]; dimensions: BreakdownDimension[] }

/** Any lead dimension cut by its values, inside the list's own filters; each row's `href` opens the list it counted. */
export function useBreakdown(dimension: string, params: Record<string, string | undefined>, enabled = true) {
  return useQuery({
    enabled,
    queryKey: ['breakdown', dimension, params],
    queryFn: () => apiGet<BreakdownData>('/analytics/breakdown', { ...params, dimension }),
    placeholderData: (previous) => previous,
  })
}
