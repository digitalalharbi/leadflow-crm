import { apiGet } from '@/lib/api'

export interface QualityFix {
  /** leads: the list is the work; repair: the repair board on this page; integrations: a source to open. */
  kind: 'leads' | 'repair' | 'integrations'
  repair?: string
  to?: string
}

export interface QualityBreakdownRow {
  key: string
  count?: number
  label?: string
  provider?: string
  /** Minutes since the source last read or sent: the lag itself. */
  minutes?: number | null
}

export interface QualityCheck {
  key: string
  count: number
  /** The leads-list query that opens exactly the rows this number counted. Empty for a check about sources. */
  filter: Record<string, string>
  group?: 'sync' | 'duplicates' | 'fields' | 'attribution' | 'lag'
  fix?: QualityFix
  /** The denominator when it is not the lead count (sources, not leads). */
  total?: number | null
  breakdown?: QualityBreakdownRow[]
}

export interface IntegrationHealth {
  id: string
  provider: string
  name: string
  status: string
  healthy: boolean
  last_synced_at: string | null
  last_error: string | null
}

export interface DataQualityReport {
  checks: QualityCheck[]
  total_issues: number
  /** The denominator: a count on its own is not a finding. */
  total_leads: number
  integrations: IntegrationHealth[]
  checked_at: string
}

export function fetchDataQuality() {
  return apiGet<DataQualityReport>('/data-quality')
}
