import { apiGet, apiPatch, apiPost } from '@/lib/api'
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
  /** Figures from the registry added to each summary. */
  kpis: string[]
  /** Null: every project the person may see. */
  project: string | null
}

export interface DigestPreview {
  title: string | null
  period: string | null
  stats: { label: string; value: string | number | null; change: number | null }[]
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
  options: { kinds: DigestKind[]; roles: string[]; detail: DigestDetail[]; kpis: { key: string; label: string }[]; projects: { id: string; name: string }[] }
  counts: Partial<Record<DeliveryStatus, number>>
  log: DigestLogRow[]
}

export const fetchDigestCentre = () => apiGet<DigestCentreData>('/digest-centre')

export const saveDigestCentre = (changes: Partial<Omit<DigestCentreSetting, 'kinds'>> & { kinds?: Partial<Record<DigestKind, boolean>> }) =>
  apiPatch<DigestCentreData>('/digest-centre', changes)

export const previewDigest = (kind: DigestKind, draft: Pick<DigestCentreSetting, 'kpis' | 'project' | 'detail'>) =>
  apiPost<DigestPreview>('/digest-centre/preview', { kind, ...draft })
