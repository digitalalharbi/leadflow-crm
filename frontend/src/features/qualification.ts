import { apiGet, apiPatch, apiPost } from '@/lib/api'
import type { Lead, QualificationCriterion } from '@/types/api'

/** Why a person says "not qualified". One word each, chosen as chips — a reason is always required. */
export const NOT_QUALIFIED_REASONS = ['wrong_number', 'not_interested', 'outside_area', 'budget_mismatch', 'not_a_buyer', 'duplicate', 'other'] as const
export type NotQualifiedReason = (typeof NOT_QUALIFIED_REASONS)[number]

export type QualifyDecision = { decision: 'qualified' } | { decision: 'not_qualified'; reason: NotQualifiedReason; note?: string }

export interface QualificationBoardData {
  counts: { qualified: number; not_qualified: number; needs_review: number; unreachable: number; unassessed: number; open: number }
  by_source: { rule: number; manual: number; none: number }
  reasons: { reason: string; count: number }[]
  rules_on: boolean
}

export type CriterionKey = 'reached' | 'replied' | 'responded_within' | 'budget' | 'form_answers' | 'city' | 'source'

export interface CriterionConfig {
  enabled: boolean
  mode: 'required' | 'optional'
  params: { minutes?: number; min?: number | null; values?: string[] }
}

export interface QualificationRules {
  /** Moves whenever the way a lead is judged moves; each verdict stores the version that gave it. */
  version?: number
  project_id?: string | null
  inherits_workspace?: boolean
  is_enabled: boolean
  min_matches: number
  criteria: Record<CriterionKey, CriterionConfig>
  reasons: string[]
}

export interface RulesRun {
  dry_run: boolean
  scanned: number
  changed: number
  skipped: number
  by_status: Record<string, number>
  samples: { uuid: string; status: string; criteria: QualificationCriterion[] }[]
}

export function decideQualification(leadId: string, decision: QualifyDecision) {
  return apiPost<{ lead: Lead }>(`/leads/${leadId}/qualification/decision`, decision)
}

export function bulkDecideQualification(uuids: string[], decision: QualifyDecision) {
  return apiPost<{ updated: number; skipped: number }>('/qualification/bulk', { uuids, ...decision })
}

export function fetchQualificationBoard() {
  return apiGet<QualificationBoardData>('/qualification/board')
}

export function fetchQualificationRules() {
  return apiGet<QualificationRules>('/settings/qualification-rules')
}

/** The rules to read, for anyone who may see leads: nothing here changes them. */
export function fetchReadableQualificationRules(project?: string | null) {
  return apiGet<Omit<QualificationRules, 'reasons'>>('/qualification/rules', project ? { project } : {})
}

/** One project's own rules; a project without any follows the workspace's (`inherits_workspace`). */
export function fetchProjectQualificationRules(project: string) {
  return apiGet<QualificationRules>('/settings/qualification-rules', project ? { project } : {})
}

export function saveQualificationRules(payload: { project?: string; is_enabled?: boolean; min_matches?: number; criteria?: Partial<Record<CriterionKey, Partial<CriterionConfig>>> }) {
  return apiPatch<QualificationRules>('/settings/qualification-rules', payload)
}

export function runQualificationRules(dryRun: boolean) {
  return apiPost<RulesRun>('/settings/qualification-rules/run', { dry_run: dryRun })
}
