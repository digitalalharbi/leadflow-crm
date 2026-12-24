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
  reconnect?: { needed: boolean; reason: 'expired' | 'refused' | 'app_changed' | null; expires_at: string | null; renewed_at?: string | null }
  /** Whether this platform can be connected by approving there, and whether the server has its app set up. */
  oauth?: { supported: boolean; available: boolean }
  /** Where the platform's app stands (the owner's console decides): no keys yet, keys awaiting the provider's review, or ready. */
  app_state?: 'missing' | 'awaiting_review' | 'ready' | 'per_workspace'
  /** Still holds keys typed in by hand before approval existed: working, and offered the approval to move to. */
  legacy_manual?: boolean
  migration?: { state: 'verifying' | 'failed' | 'done'; note: string | null; at: string | null } | null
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

/** The platforms whose leads can be pulled over the same connection (X by its own keys, the rest by approval). */
export const LEADS_BY_APPROVAL: AdPlatformKey[] = ['tiktok', 'snapchat', 'linkedin', 'x']

/** Platforms whose lead intake gets a status chip on the card. */
export const LEAD_FLOW_PLATFORMS: AdPlatformKey[] = ['tiktok', 'snapchat', 'linkedin', 'x']

export const leadsFromAccount = (platform: AdPlatformKey, body: { account_id: string; page_id?: string }) =>
  apiPost<{ ok: boolean }>(`/ad-connections/${platform}/leads`, body)

export const testAdConnection = (platform: AdPlatformKey) =>
  apiPost<{ ok: boolean; accounts?: number; error?: string; connection: AdConnectionView }>(`/ad-connections/${platform}/test`)

/** What the platform did with the grant: handed back, not asked (documents no way), failed, or a token the person pasted. */
export type RevokeResult = 'revoked' | 'unsupported' | 'failed' | 'not_ours'

export const disconnectAdConnection = (platform: AdPlatformKey) => apiDelete<{ revoke: RevokeResult }>(`/ad-connections/${platform}`)

export interface SnapchatFormRow {
  form_id: string
  registered_at: string | null
  last_delivery_at: string | null
  /** Null until a delivery was counted: shown as a dash, never as zero. */
  received: number | null
  failed: number
}

export interface PlatformLeadForm { external_id: string; name: string; status?: string | null; account?: string }

/** The forms the ad account lists, to pick from as chips. */
export const fetchLeadForms = (platform: AdPlatformKey) =>
  apiGet<{ supported: boolean; forms: PlatformLeadForm[]; error?: string }>(`/ad-connections/${platform}/lead-forms`)

export const fetchSnapchatForms = () =>
  apiGet<{ webhook_url: string | null; forms: SnapchatFormRow[] }>('/ad-connections/snapchat/lead-webhook')

/** The secret comes back in this reply only: keep it in memory, never in a cache or storage. */
export const registerSnapchatForm = (formId: string) =>
  apiPost<{ ok: boolean; form_id: string; webhook_url: string; secret: string }>('/ad-connections/snapchat/lead-webhook', { form_id: formId })

export interface LinkedInNotifications { available: boolean; subscribed_at: string | null }

export const fetchLinkedInNotifications = () => apiGet<LinkedInNotifications>('/ad-connections/linkedin/lead-notifications')

/** Asks LinkedIn to notify the workspace's own sponsored account's leads at the platform's callback. */
export const subscribeLinkedInNotifications = () => apiPost<{ ok: boolean; subscribed_at: string }>('/ad-connections/linkedin/lead-notifications')
