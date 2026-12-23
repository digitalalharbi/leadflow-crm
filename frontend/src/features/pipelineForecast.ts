import { useQuery } from '@tanstack/react-query'
import { apiGet, apiPost, apiPut } from '@/lib/api'

/** The stages money waits in; the same list the server forecasts. */
export const FORECAST_STAGES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'] as const
export type ForecastStage = (typeof FORECAST_STAGES)[number]

export interface StalledLead {
  id: string
  name: string
  idle_days: number
  assignee: string | null
  whatsapp: string | null
  phone: string | null
  expected_value: number | null
}

export interface ForecastStageData {
  status: ForecastStage
  count: number
  /** Leads in the stage with a value entered. */
  valued: number
  /** Sum of entered values; null (a dash) when nobody entered one. */
  stage_value: number | null
  /** Percent, from the workspace or from its own history; null when neither exists. */
  probability: number | null
  probability_source: 'workspace' | 'history' | null
  weighted_value: number | null
  avg_age_days: number | null
  stalled: number
  stalled_leads: StalledLead[]
}

export interface PipelineForecastData {
  stages: ForecastStageData[]
  totals: {
    count: number
    valued: number
    pipeline_value: number | null
    weighted_value: number | null
    weighted_complete: boolean
    stalled: number
  }
  stalled_after_days: number
  min_sample: number
  currency: string
  configured: Partial<Record<ForecastStage, number>>
}

export interface WinLossRow {
  key: string
  label: string | null
  won: number
  lost: number
  closed: number
  win_rate: number | null
}

export interface WinLossData {
  closed: { won: number; lost: number; win_rate: number | null }
  source: WinLossRow[]
  campaign: WinLossRow[]
  owner: WinLossRow[]
  reason: { total: number; rows: { key: string; label: string | null; count: number; share: number | null }[] }
}

export function usePipelineForecast() {
  return useQuery({ queryKey: ['pipeline', 'forecast'], queryFn: () => apiGet<PipelineForecastData>('/pipeline/forecast') })
}

export function usePipelineWinLoss() {
  return useQuery({ queryKey: ['pipeline', 'win-loss'], queryFn: () => apiGet<WinLossData>('/pipeline/win-loss') })
}

/** What an open deal is expected to close for; null removes it (a dash, never a zero). */
export function setExpectedValue(leadId: string, value: number | null) {
  return apiPut<{ id: string; expected_value: number | null }>(`/pipeline/leads/${leadId}/value`, { expected_value: value })
}

/** The workspace's own chance of closing per stage; null puts a stage back to "from history". */
export function setStageProbabilities(probabilities: Partial<Record<ForecastStage, number | null>>) {
  return apiPut<{ configured: Partial<Record<ForecastStage, number>> }>('/pipeline/stage-probabilities', { probabilities })
}

/** One-tap nudge: a follow-up due at a time, which also takes the lead out of "stalled". */
export function nudgeLead(leadId: string, dueAt: Date, note?: string) {
  return apiPost('/follow-ups', { lead_id: leadId, due_at: dueAt.toISOString(), ...(note ? { note } : {}) })
}
