import { apiGet, apiPost } from '@/lib/api'

export type RepairKind = 'attribution' | 'duplicates' | 'stuck_state' | 'stuck_messages' | 'counts'

export interface RepairSummaryKind {
  kind: RepairKind
  /** Proposals in the first batch a machine can write. */
  fixable: number
  /** Proposals only a person can settle (a lost lead with no reason). */
  needs_person: number
  /** More rows exist beyond the first batch: the figure is a floor, shown with a plus. */
  more: boolean
}

export interface RepairSummary {
  kinds: RepairSummaryKind[]
  can_apply: boolean
  undo_days: number
}

export interface RepairChange {
  field: string
  before: string | null
  after: string | null
}

export interface RepairProposal {
  key: string
  label: string
  applicable: boolean
  evidence: string | null
  changes: RepairChange[]
  extra: Record<string, unknown>
}

export interface RepairPreview {
  items: RepairProposal[]
  next: string | null
  meta: { parity?: { checked: number; differ: { rule: string; count: number; list: number }[] } }
}

export interface AppliedRepair {
  id: string
  kind: RepairKind
  label: string | null
  status: 'applied' | 'undone'
  fields: string[]
  by: string | null
  applied_at: string
  expires_at: string
  can_undo: boolean
}

export const repairKinds: RepairKind[] = ['attribution', 'duplicates', 'stuck_state', 'stuck_messages', 'counts']

export const fetchRepairSummary = () => apiGet<RepairSummary>('/data-quality/repairs')

export const fetchRepairPreview = (kind: RepairKind, cursor?: string | null) =>
  apiGet<RepairPreview>(`/data-quality/repairs/${kind}`, cursor ? { cursor } : undefined)

export const applyRepairs = (kind: RepairKind, keys: string[]) =>
  apiPost<{ applied: string[]; skipped: number }>(`/data-quality/repairs/${kind}/apply`, { keys })

export const fetchAppliedRepairs = () => apiGet<AppliedRepair[]>('/data-quality/repairs/applied')

export const undoRepair = (id: string) =>
  apiPost<{ restored: number; conflicts: number }>(`/data-quality/repairs/applied/${id}/undo`)

/** Whole days left to undo, never negative. */
export function undoDaysLeft(expiresAt: string, now = Date.now()): number {
  return Math.max(0, Math.ceil((new Date(expiresAt).getTime() - now) / 86_400_000))
}
