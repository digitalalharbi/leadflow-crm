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

export interface CrossCell { row: string | null; col: string | null; count: number; href: string | null }
export interface CrossData { dimension: string; by: string; total: number; /** null when the remainder is small and withheld from an outside reader */ outside: number | null; rows: (string | null)[]; cols: (string | null)[]; cells: CrossCell[] }

/** Two fixed columns at once: each cell is the length of the list its `href` opens. Internal only. */
export function useBreakdownCross(dimension: string, by: string, params: Record<string, string | undefined>) {
  return useQuery({
    queryKey: ['breakdown-cross', dimension, by, params],
    queryFn: () => apiGet<CrossData>('/analytics/breakdown', { ...params, dimension, by }),
    enabled: dimension !== by,
    placeholderData: (previous) => previous,
  })
}
