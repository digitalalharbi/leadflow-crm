import { useQuery } from '@tanstack/react-query'
import type { Proposal } from '@/features/proposals'
import { apiDelete, apiGet, apiPatch, apiPost } from '@/lib/api'

export type CustomTrigger = 'manual' | 'schedule' | 'condition'
/** What started a run: a trigger, or the automatic second try after a failed one. */
export type RunTrigger = CustomTrigger | 'retry'
export type CustomMode = 'recommend' | 'auto'
export type CustomCadence = 'hourly' | 'daily' | 'weekly'
export type RunOutcome = 'ok' | 'quiet' | 'duplicate' | 'skipped' | 'failed'

export interface CustomAgent {
  id: string
  name: string
  role: string
  tools: string[]
  trigger: CustomTrigger
  trigger_config: { cadence?: CustomCadence; hour?: number; weekday?: number; condition?: string } | null
  mode: CustomMode
  is_paused: boolean
  last_run_at: string | null
  last_outcome: RunOutcome | null
  runs_today: number
  /** When a failed unattended run will be tried again, or null. */
  retry_at: string | null
}

export interface CustomAgentRun {
  id: string
  trigger: RunTrigger
  outcome: RunOutcome
  reason: 'paused' | 'daily_cap' | null
  mode: CustomMode
  engine: 'ai' | 'rules' | null
  findings: number
  proposals: number
  tools: string[]
  note: string | null
  at: string | null
  /** The proposals this run filed that the viewer may decide: empty for someone without that right. */
  items: Proposal[]
}

export interface CustomAgentList {
  agents: CustomAgent[]
  tools: string[]
  conditions: string[]
  limits: { agents: number; daily_runs: number }
}

/** What the form sends; the server re-checks every field against its own whitelist and limits. */
export interface CustomAgentInput {
  name: string
  role: string
  tools: string[]
  trigger: CustomTrigger
  cadence?: CustomCadence
  hour?: number
  weekday?: number
  condition?: string
  mode: CustomMode
}

export const useCustomAgents = () => useQuery({ queryKey: ['custom-agents'], queryFn: () => apiGet<CustomAgentList>('/agents/custom') })

export const useCustomAgentRuns = (id: string | null) =>
  useQuery({
    queryKey: ['custom-agent-runs', id],
    queryFn: () => apiGet<{ runs: CustomAgentRun[] }>(`/agents/custom/${id}/runs`).then((r) => r.runs),
    enabled: id !== null,
  })

export const createCustomAgent = (input: CustomAgentInput) => apiPost<{ agent: CustomAgent }>('/agents/custom', input)
export const updateCustomAgent = (id: string, input: CustomAgentInput) => apiPatch<{ agent: CustomAgent }>(`/agents/custom/${id}`, input)
export const deleteCustomAgent = (id: string) => apiDelete(`/agents/custom/${id}`)
export const setCustomAgentPaused = (id: string, paused: boolean) => apiPost<{ agent: CustomAgent }>(`/agents/custom/${id}/${paused ? 'pause' : 'resume'}`)
export const runCustomAgent = (id: string) => apiPost<{ run: CustomAgentRun }>(`/agents/custom/${id}/run`)
