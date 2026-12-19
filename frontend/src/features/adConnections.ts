import { useQuery } from '@tanstack/react-query'
import { apiDelete, apiGet, apiPost, apiPut } from '@/lib/api'
import type { AdPlatformKey } from '@/features/campaigns'

export type LadderState = 'not_configured' | 'code_verified' | 'sandbox_verified' | 'ready' | 'live_verified' | 'production_verified'

export const LADDER: LadderState[] = ['not_configured', 'code_verified', 'sandbox_verified', 'ready', 'live_verified', 'production_verified']

export interface AdConnectionView {
  platform: AdPlatformKey
  built: boolean
  state: LadderState
  mode: 'live' | 'sandbox'
  required: string[]
  optional: string[]
  filled: string[]
  config: Record<string, unknown>
  capabilities: Record<string, { supported: boolean; reason?: string }>
  last_test_ok_at: string | null
  last_sync_ok_at: string | null
  last_error: string | null
  stand_in: boolean
  /** Whether the approval has ended or was refused, so one tap should redo it. */
  reconnect?: { needed: boolean; reason: 'expired' | 'refused' | null; expires_at: string | null }
  /** Whether this platform can be connected by approving there, and whether the server has its app set up. */
  oauth?: { supported: boolean; available: boolean }
}

export const AD_PLATFORMS: AdPlatformKey[] = ['meta', 'tiktok', 'google_ads', 'snapchat', 'x', 'linkedin']

export function useAdConnection(platform: AdPlatformKey) {
  return useQuery({
    queryKey: ['ad-connection', platform],
    queryFn: () => apiGet<{ connection: AdConnectionView }>(`/ad-connections/${platform}`).then((r) => r.connection),
  })
}

export const saveAdConnection = (platform: AdPlatformKey, body: { credentials?: Record<string, string>; config?: Record<string, unknown>; mode?: string }) =>
  apiPut<{ connection: AdConnectionView }>(`/ad-connections/${platform}`, body)

export const authorizeAdConnection = (platform: AdPlatformKey) =>
  apiPost<{ url: string }>(`/ad-connections/${platform}/authorize`)

export interface AdAccountChoice {
  id: string
  name: string | null
  currency: string | null
  selected: boolean
}

export const fetchAdAccounts = (platform: AdPlatformKey) =>
  apiGet<{ accounts: AdAccountChoice[] }>(`/ad-connections/${platform}/accounts`)

export const chooseAdAccounts = (platform: AdPlatformKey, ids: string[]) => apiPut(`/ad-connections/${platform}/accounts`, { ids })

export const syncAdConnection = (platform: AdPlatformKey) => apiPost<{ accounts: number; campaigns: number }>(`/ad-connections/${platform}/sync`)

/** The platforms whose lead forms can ride on the same approval. */
export const LEADS_BY_APPROVAL: AdPlatformKey[] = ['tiktok', 'snapchat']

export const leadsFromAccount = (platform: AdPlatformKey, body: { account_id: string; page_id?: string }) =>
  apiPost<{ ok: boolean }>(`/ad-connections/${platform}/leads`, body)

export const testAdConnection = (platform: AdPlatformKey) =>
  apiPost<{ ok: boolean; accounts?: number; error?: string; connection: AdConnectionView }>(`/ad-connections/${platform}/test`)

export const disconnectAdConnection = (platform: AdPlatformKey) => apiDelete(`/ad-connections/${platform}`)
