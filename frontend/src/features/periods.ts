import { apiGet } from '@/lib/api'

export interface LeadPeriod {
  key: 'today' | 'yesterday' | 'last7' | 'last30' | 'since_launch'
  from: string | null
  to: string | null
  /** The length of the list `href` opens; null when there is no start (no lead yet), never 0. */
  count: number | null
  href: string | null
}

export function fetchLeadPeriods() {
  return apiGet<{ periods: LeadPeriod[] }>('/analytics/periods').then((r) => r.periods)
}
