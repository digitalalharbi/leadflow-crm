import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

/** The status words of CLAUDE.md. A cell with no status is "not offered", and carries the reason. */
export type CapabilityStatus = 'VERIFIED' | 'IMPLEMENTED_NOT_VERIFIED' | 'AWAITING_CREDENTIALS' | 'BLOCKED_EXTERNAL'

export const CAPABILITIES = ['oauth', 'lead_pull', 'webhook', 'periodic_sync', 'history_import', 'conversions', 'messaging', 'reconnect'] as const
export type Capability = (typeof CAPABILITIES)[number]

export interface CapabilityCell {
  status: CapabilityStatus | null
  reason?: string
}

export type CapabilityRow = Record<Capability, CapabilityCell>

export interface PlatformSummary { status: CapabilityStatus; awaiting: string[]; /** Names of the console settings the platform owner still has to enter; never a value. */ owner_needs?: string[] }

type CapabilitiesAnswer = { platforms: Record<string, CapabilityRow>; summary?: Record<string, PlatformSummary> }

const capabilitiesQuery = {
  queryKey: ['integration-capabilities'],
  queryFn: () => apiGet<CapabilitiesAnswer>('/integrations/capabilities'),
  staleTime: 5 * 60_000,
}

/** What each platform can do here, read from the server; the screen never decides it. */
export function useCapabilities() {
  return useQuery({ ...capabilitiesQuery, select: (r) => r.platforms })
}

/** One honest word per platform (AWAITING_CREDENTIALS while the console lacks its app keys), same request as the matrix. */
export function useCapabilitySummary() {
  return useQuery({ ...capabilitiesQuery, select: (r) => r.summary })
}
