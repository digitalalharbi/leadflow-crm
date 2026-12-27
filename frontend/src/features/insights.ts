import { apiGet, apiPost } from '@/lib/api'

export type InsightTone = 'bad' | 'warn' | 'good' | 'neutral'

export interface InsightCard {
  key: 'holds_expiring' | 'interested_waiting' | 'visit_gap' | 'no_shows' | 'funnel_leak' | 'best_campaign' | 'wasted_spend' | 'top_partner'
  tone: InsightTone
  values: Record<string, string | number>
  href: string | null
}

export type AnomalyKind = 'lead_spike' | 'lead_drop' | 'cpl_spike' | 'qualified_rate_drop' | 'no_response_spike' | 'tracking_drop' | 'spend_no_qualified' | 'manual_spend_stale' | 'backlog_growth' | 'source_silent' | 'stalled_opportunities' | 'outcome_unlogged' | 'assignment_delay'

export interface Anomaly {
  id: string
  kind: AnomalyKind
  subject: string | null
  severity: 'warning' | 'critical'
  observed: number
  expected: number
  detected_on: string
  /** Observed against expected, a percentage; null (a dash) when nothing was expected. */
  change_pct?: number | null
  /** The real list behind the figure, with the filters that make its length the figure. */
  href?: string | null
  /** Why it was raised, in counts: the history compared, the records behind it and the line in force. */
  why?: { rule: string; baseline_days: number; sample: number | null; threshold: number | null; threshold_unit: string | null; confidence: 'high' | 'medium' | 'low' } | null
  /** The platform that moved most against its own earlier daily average. */
  driver?: { platform: string; observed: number; expected: number } | null
}

export interface Insights {
  cards: InsightCard[]
  anomalies: Anomaly[]
}

export function fetchInsights() {
  return apiGet<Insights>('/insights')
}

export function dismissAnomaly(id: string) {
  return apiPost<{ dismissed: boolean }>(`/anomalies/${id}/dismiss`)
}
