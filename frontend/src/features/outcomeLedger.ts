import { queryOptions } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

export type OutcomeState = 'supported' | 'conditional' | 'unverified' | 'unsupported'
export type OutcomeEvent = 'qualified' | 'appointment' | 'won' | 'interested' | 'reservation'

export const OUTCOME_EVENTS: OutcomeEvent[] = ['qualified', 'appointment', 'won', 'interested', 'reservation']

export interface CapabilityRow {
  platform: string
  approved: boolean
  note: string
  needs: string | null
  events: Record<OutcomeEvent, OutcomeState>
}

export interface LedgerItem {
  event_id: string
  platform: string
  event: OutcomeEvent
  status: string
  reason: string | null
  value: string | null
  currency: string
  value_basis: 'confirmed' | 'estimated' | null
  consent_state: string | null
  occurred_at: string | null
  sent_at: string | null
  attempts: number
  lead: { id: string; name: string } | null
  project: { id: string; name: string } | null
}

export interface LedgerPage {
  items: LedgerItem[]
  totals: Record<string, number>
  meta: { page: number; last_page: number; total: number }
}

export interface LedgerDetail {
  item: LedgerItem
  preview: {
    event_id: string
    event_name: string
    fields: string[]
    identifiers: string[]
    value: string | null
    currency: string
    value_basis: 'confirmed' | 'estimated' | null
    consent_state: string
    would_send: boolean
    held_because: string | null
    capability: OutcomeState
  }
  attempts: { outcome: string; http_status: number | null; reason: string | null; response: string | null; at: string }[]
}

/** Statuses in the order a person reads them: sent first, then waiting, then held back, then lost. */
export const LEDGER_STATUSES = ['sent', 'pending', 'awaiting_provider_approval', 'awaiting_credentials', 'blocked_consent', 'unsupported', 'unmatchable', 'failed'] as const

export const STATUS_TONE: Record<string, string> = {
  sent: 'var(--color-status-won)',
  pending: 'var(--color-warning)',
  sending: 'var(--color-warning)',
  awaiting_provider_approval: 'var(--color-ink-subtle)',
  awaiting_credentials: 'var(--color-warning)',
  blocked_consent: 'var(--color-danger)',
  unsupported: 'var(--color-ink-subtle)',
  unmatchable: 'var(--color-ink-subtle)',
  failed: 'var(--color-danger)',
}

export const capabilitiesQuery = queryOptions({
  queryKey: ['conversion-capabilities'],
  queryFn: () => apiGet<{ matrix: CapabilityRow[] }>('/conversions/capabilities').then((r) => r.matrix),
})

export const ledgerQuery = (status: string, platform: string) => queryOptions({
  queryKey: ['conversion-ledger', status, platform],
  queryFn: () => apiGet<LedgerPage>('/conversions/ledger', { status: status || undefined, platform: platform || undefined, per_page: 10 }),
})

export const ledgerDetailQuery = (eventId: string) => queryOptions({
  queryKey: ['conversion-ledger', 'detail', eventId],
  queryFn: () => apiGet<LedgerDetail>(`/conversions/ledger/${eventId}`),
})
