import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'
import type { CapabilityStatus } from '@/features/integrationCapabilities'

/** The four sources that need no platform's keys, each read from the server in one shape. */
export const NON_AD_SOURCES = ['website', 'external_crm', 'qr', 'api_key'] as const
export type NonAdSourceKey = (typeof NON_AD_SOURCES)[number]

export interface NonAdSource {
  key: NonAdSourceKey
  /** The unified status word (the capability summary's), never LIVE_VERIFIED from here. */
  status: CapabilityStatus
  state: 'never' | 'ok' | 'quiet' | 'failing'
  period_days: number
  last_success_at: string | null
  last_error: { reason: string; outcome: string; at: string } | null
  /** People taken in as new, people who came back, and the distinct people either way: lists of exactly these lengths. */
  received: number
  returning: number
  unique: number
}

export const isNonAdSource = (key: string): key is NonAdSourceKey => (NON_AD_SOURCES as readonly string[]).includes(key)

export const nonAdSourcesQuery = {
  queryKey: ['integration-hub', 'sources'],
  queryFn: () => apiGet<{ sources: NonAdSource[] }>('/integrations/hub/sources').then((r) => r.sources),
  staleTime: 30_000,
}

export function useNonAdSources() {
  return useQuery(nonAdSourcesQuery)
}

/** The list behind each number: the same definition the server counted with. */
export const sourceList = (key: string, kind: 'received' | 'duplicates' | 'all', days: number) => `/leads?source_channel=${encodeURIComponent(key)}&source_kind=${kind}&source_days=${days}`
