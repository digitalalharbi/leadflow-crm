import { useQuery } from '@tanstack/react-query'
import { apiGet, apiPost } from '@/lib/api'

/** The shape a recommended action takes (M8's contract); filing one is the team's, approving it is a person's. */
export interface BriefingProposal {
  signal_kind: 'agent'
  signal_ref: string
  action: string
  owner_role: string
  metric: string
  sensitive: boolean
}

export interface RiskFinding {
  metric: string
  count: number
  share_of_open: number | null
  why: string
  evidence: { id: string; name: string; project: { id: string; name: string } | null; temperature: string | null; days_idle: number }[]
  proposal: BriefingProposal
}

export interface BriefingAi {
  state: 'used' | 'unavailable' | 'failed' | 'nothing_to_explain'
  reason?: string | null
  model?: string | null
  explanation?: string
  sources?: { rule: string; count: number | null; list: string | null }[]
  confidence?: 'high' | 'medium' | 'low'
  reordered?: boolean
}

export interface LostRisk {
  agent: 'lost_risk'
  uses_ai: boolean
  basis: 'rules' | 'rules+model'
  ai?: BriefingAi
  scope: 'workspace' | 'mine'
  open: number
  findings: RiskFinding[]
  generated_at: string
}

export interface Conversion {
  agent: 'conversion'
  uses_ai: boolean
  ai?: BriefingAi
  total: number
  steps: { step: string; count: number; from: string; rate: number | null; lost: number }[]
  biggest_leak: string | null
  generated_at: string
}

export interface TodayPriorities {
  agent: 'today_priorities'
  uses_ai: boolean
  ai?: BriefingAi
  counts: Record<string, number>
  items: { id: string; name: string; project: { id: string; name: string } | null; kind: string; temperature: string | null; due_at: string | null; minutes_left: number | null; why: string }[]
  truncated: boolean
  generated_at: string
}

export const useLostRisk = () => useQuery({ queryKey: ['briefing', 'lost-risk'], queryFn: async () => (await apiGet<{ briefing: LostRisk }>('/agents/briefings/lost-risk')).briefing })
export const useConversion = () => useQuery({ queryKey: ['briefing', 'conversion'], queryFn: async () => (await apiGet<{ briefing: Conversion }>('/agents/briefings/conversion')).briefing })
export const useTodayPriorities = () => useQuery({ queryKey: ['briefing', 'today'], queryFn: async () => (await apiGet<{ briefing: TodayPriorities }>('/agents/briefings/today')).briefing })

/** File the finding as a recommended action; nothing is carried out by filing it. */
export const fileProposal = (finding: RiskFinding) => apiPost('/recommended-actions', { ...finding.proposal, reason: finding.why })
