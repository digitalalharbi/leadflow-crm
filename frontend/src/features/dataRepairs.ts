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

export type GapReason = 'fixable_payload' | 'fixable_structure' | 'ids_not_synced' | 'partial_names' | 'no_attribution_keys' | 'empty_payload'
export type GapAction = 'repair' | 'sync_account' | 'fix_feed' | 'create_link'

export interface AttributionGaps {
  platform: string | null
  total: number
  /** How many of the newest were read for their cause; the causes below add up to this, not to the total. */
  sampled: number
  by_platform: Record<string, number>
  by_provider: Record<string, number>
  reasons: Array<{ reason: GapReason; count: number; action: GapAction }>
  reasons_by_provider: Record<string, Partial<Record<GapReason, number>>>
  payload_keys: Array<{ key: string; count: number }>
}

export const fetchAttributionGaps = (platform: string | null) =>
  apiGet<AttributionGaps>('/data-quality/attribution-gaps', platform ? { platform } : undefined)

export interface AttributionRunPreview {
  platform: string | null
  counts: { scanned: number; matched: number; enriched: number; unmatched: number; duplicate: number }
  /** False when more candidates wait beyond this batch: the figures are for this batch only. */
  complete: boolean
  effect: {
    before: { leads: number; with_campaign: number; unknown: number }
    after: { leads: number; with_campaign: number; unknown: number }
    campaigns: Array<{ name: string; before: number; after: number; delta: number }>
  }
  token: string
  can_apply: boolean
}

export interface AttributionRunResult {
  applied: number
  skipped: number
  matches_preview: boolean
  actual_after: { leads: number; with_campaign: number; unknown: number }
}

export const fetchAttributionRunPreview = (platform: string | null) =>
  apiGet<AttributionRunPreview>('/data-quality/attribution-run/preview', platform ? { platform } : undefined)

/** Applies exactly the previewed run: the token names it, the confirmation is the person's. */
export const applyAttributionRun = (platform: string | null, token: string) =>
  apiPost<AttributionRunResult>('/data-quality/attribution-run/apply', { platform, token, confirm: true })
