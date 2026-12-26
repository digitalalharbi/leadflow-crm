import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

export interface BreakdownRow { value: string | null; count: number; share: number | null; href: string | null }
export interface BreakdownDimension { key: string; label: string | null; kind: 'column' | 'field' }
export interface BreakdownData { dimension: string; total: number; rows: BreakdownRow[]; dimensions: BreakdownDimension[] }

/** Any lead dimension cut by its values, inside the list's own filters; each row's `href` opens the list it counted. */
export function useBreakdown(dimension: string, params: Record<string, string | undefined>) {
  return useQuery({
    queryKey: ['breakdown', dimension, params],
    queryFn: () => apiGet<BreakdownData>('/analytics/breakdown', { ...params, dimension }),
    placeholderData: (previous) => previous,
  })
}

export interface CrossCell { row: string | null; col: string | null; count: number; href: string | null }
export interface CrossData { dimension: string; by: string; total: number; outside: number; rows: (string | null)[]; cols: (string | null)[]; cells: CrossCell[] }

/** Two fixed columns at once: each cell is the length of the list its `href` opens. Internal only. */
export function useBreakdownCross(dimension: string, by: string, params: Record<string, string | undefined>) {
  return useQuery({
    queryKey: ['breakdown-cross', dimension, by, params],
    queryFn: () => apiGet<CrossData>('/analytics/breakdown', { ...params, dimension, by }),
    enabled: dimension !== by,
    placeholderData: (previous) => previous,
  })
}
