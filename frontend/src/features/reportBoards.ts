import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'
import type { SharedReportData } from '@/features/reportShares'

export type BoardSection = 'platforms' | 'campaigns' | 'sources' | 'loss_reasons' | 'team' | 'funnel'

export interface BoardFilters {
  date_from?: string
  date_to?: string
  project_id?: string
  'platform[]'?: string
  assigned_to?: string
}

/**
 * The analytics screen's boards, built on the server by the code a live or a saved report is built by. What the person
 * may not see is not in the answer (`withheld`), and the screen's filters are applied there, not by hiding rows.
 */
export function useReportBoards(sections: BoardSection[], filters: BoardFilters, enabled = true) {
  const params = {
    sections,
    date_from: filters.date_from,
    date_to: filters.date_from && filters.date_to ? filters.date_to : undefined,
    days: filters.date_from ? undefined : 30,
    project_id: filters.project_id,
    'platform[]': filters['platform[]'],
    assigned_to: filters.assigned_to,
  }

  return useQuery({
    queryKey: ['report-boards', sections, params],
    queryFn: () => apiGet<SharedReportData & { withheld?: string[] }>('/reports/boards', params as Record<string, unknown>),
    enabled,
  })
}
