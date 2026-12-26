import { apiGet } from '@/lib/api'

export const AUDIT_CATEGORIES = ['assignment', 'status', 'reservation', 'visit', 'deal', 'automation', 'reports', 'permissions', 'campaigns', 'other'] as const
export type AuditCategory = (typeof AUDIT_CATEGORIES)[number]

export interface AuditEntry {
  id: string
  at: string
  category: AuditCategory
  action: string
  actor: string | null
  subject: string | null
  before: string | null
  after: string | null
  /** A person pressed it, a rule or the journey did, or a sweep did. */
  source: 'user' | 'automation' | 'system'
  lead_id: string | null
}

/** What the window holds, counted by the server over everything the workspace may read (not over the page of rows). */
export interface AuditSummary {
  total: number
  categories: Partial<Record<AuditCategory, number>>
  sources: Record<'user' | 'automation' | 'system', number>
  actors: { id: string; name: string; count: number }[]
  buckets: { key: string; count: number }[]
  monthly: boolean
}

export interface AuditFilters { category?: AuditCategory | ''; source?: AuditEntry['source'] | ''; actor?: string | null; bucket?: string | null; action?: string | null; limit?: number }

export function fetchAudit(filters: AuditFilters, days: number) {
  const params: Record<string, string | number> = { days }
  if (filters.category) params.category = filters.category
  if (filters.source) params.source = filters.source
  if (filters.actor) params.actor = filters.actor
  if (filters.bucket) params.bucket = filters.bucket
  if (filters.action) params.action = filters.action
  if (filters.limit) params.limit = filters.limit

  return apiGet<{ entries: AuditEntry[]; categories: AuditCategory[]; summary?: AuditSummary }>('/audit', params)
}
