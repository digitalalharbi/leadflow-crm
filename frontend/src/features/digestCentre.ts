import { apiGet, apiPatch } from '@/lib/api'
import type { DeliveryStatus } from '@/features/emailDeliveries'

export type DigestKind = 'daily_sales' | 'weekly_marketing' | 'weekly_executive' | 'monthly_executive'
export type DigestDetail = 'brief' | 'full'

export interface DigestCentreSetting {
  kinds: Record<DigestKind, boolean>
  send_hour: number
  /** Null: the workspace's own time zone. */
  timezone: string | null
  /** Empty: every role that chose a summary. */
  roles: string[]
  detail: DigestDetail
}

export interface DigestLogRow {
  id: string
  kind: DigestKind
  to: string
  status: DeliveryStatus
  attempts: number
  error: string | null
  created_at: string | null
  sent_at: string | null
}

export interface DigestCentreData {
  centre: DigestCentreSetting
  effective_timezone: string
  options: { kinds: DigestKind[]; roles: string[]; detail: DigestDetail[] }
  counts: Partial<Record<DeliveryStatus, number>>
  log: DigestLogRow[]
}

export const fetchDigestCentre = () => apiGet<DigestCentreData>('/digest-centre')

export const saveDigestCentre = (changes: Partial<Omit<DigestCentreSetting, 'kinds'>> & { kinds?: Partial<Record<DigestKind, boolean>> }) =>
  apiPatch<DigestCentreData>('/digest-centre', changes)
