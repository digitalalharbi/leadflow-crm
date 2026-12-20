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

/** What each platform can do here, read from the server; the screen never decides it. */
export function useCapabilities() {
  return useQuery({
    queryKey: ['integration-capabilities'],
    queryFn: () => apiGet<{ platforms: Record<string, CapabilityRow> }>('/integrations/capabilities').then((r) => r.platforms),
    staleTime: 5 * 60_000,
  })
}
