import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

export const DECISION_SURFACES = ['command', 'marketing', 'sales', 'team', 'whatsapp', 'health'] as const
export type DecisionSurface = (typeof DECISION_SURFACES)[number]
export const DECISION_LEVELS = ['platform', 'campaign', 'ad', 'link', 'form'] as const
export type DecisionLevel = (typeof DECISION_LEVELS)[number]

/** One figure: a value, what it is made of, and — when the value is null — why. A real zero is 0, never a dash. */
export interface DecisionFigure { value: number | null; numerator: number; denominator: number; reason: 'no_denominator' | 'no_spend' | 'mixed_currency' | 'revenue_not_recorded' | null }

export type DecisionMetricKey =
  | 'attempt_coverage' | 'contact_rate' | 'qualification_rate' | 'visit_rate' | 'win_rate' | 'attribution_coverage'
  | 'cpl' | 'cost_per_qualified' | 'cost_per_visit' | 'cost_per_sale' | 'roas'

export interface DecisionCounts {
  accepted: number; eligible: number; attempted: number; reached: number; qualified: number; visits: number; won: number; attributed: number
  unattempted: number; unattributed: number
}

/** What the server sends for one cohort. Money is absent (not hidden) when the viewer may not have it. */
export interface DecisionCohort {
  counts: DecisionCounts
  metrics: Partial<Record<DecisionMetricKey, DecisionFigure>>
  spend?: number | null
  revenue?: number
  mixed_currency?: boolean
  /** The same figures a period earlier: present only when the report compares; null when that period had no accepted leads. */
  previous?: { metrics: Partial<Record<DecisionMetricKey, DecisionFigure>>; counts: Partial<DecisionCounts> } | null
}

export interface DecisionMeta { from: string; to: string; timezone: string; currency: string; cohort: 'accepted'; model: string }

export interface DecisionRow extends DecisionCohort {
  key: string | null; name: string | null; unattributed: boolean; sample: number; low_sample: boolean; rest?: number
}

export interface DecisionPayload extends DecisionCohort {
  surface: DecisionSurface
  meta: DecisionMeta
  funnel?: Record<string, number>
  series?: { date: string; accepted: number; eligible: number; attempted: number; reached: number; qualified: number; won: number }[]
  inventory?: Record<string, number>
  activity?: { attempts: number; leads_attempted: number; first_contacts: number; qualified: number; won: number }
  sources?: DecisionRow[]
  origins?: Record<'tracked' | 'campaign' | 'organic' | 'untraceable' | 'paid_missing', number>
  attribution_problems?: { platform: string; leads: number; missing: number; missing_percent: number | null; action: string }[]
  level?: DecisionLevel
  rows?: (DecisionRow | (DecisionCohort & { owner_id: string | null; name: string | null; unassigned: boolean; sample: number; low_sample: boolean }))[]
  min_sample?: number
  loss_reasons?: { total: number; rows: { key: string; label: string | null; count: number; share: number | null }[] }
  whatsapp?: { connected: boolean; clicks: number; visitors: number; inbound_messages: number | null; inbound_senders: number | null; unavailable: 'not_connected' | null }
  health?: { origins: DecisionPayload['origins']; problems: DecisionPayload['attribution_problems']; no_project: number; no_owner: number; no_phone: number }
}

export interface DecisionFilters { from?: string; to?: string; project_id?: string; platform?: string; level?: DecisionLevel }

export function useDecision(surface: DecisionSurface, f: DecisionFilters) {
  const params = { from: f.from, to: f.from && f.to ? f.to : undefined, days: f.from ? undefined : 30, project_id: f.project_id || undefined, 'platform[]': f.platform || undefined, level: surface === 'marketing' ? f.level : undefined }

  return useQuery({ queryKey: ['decision', surface, params], queryFn: () => apiGet<DecisionPayload>(`/reports/decision/${surface}`, params as Record<string, unknown>), staleTime: 30_000 })
}
