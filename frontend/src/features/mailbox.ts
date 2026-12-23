import { apiDelete, apiGet, apiPost } from '@/lib/api'

export type MailboxProvider = 'gmail' | 'outlook'

/** One mailbox provider, as the workspace sees it. Never a token: only what a person needs to act. */
export interface MailboxRow {
  key: MailboxProvider
  /** False when the platform owner has not entered the OAuth app yet: nothing the workspace can do. */
  platform_configured: boolean
  connected: boolean
  address: string | null
  status: string
  needs_reconnect: boolean
  last_error: string | null
  last_synced_at: string | null
  replies: number
  sends: number
}

export interface MailboxState {
  providers: MailboxRow[]
  /** The one mailbox email currently leaves from, if any. */
  active: MailboxProvider | null
}

export const mailboxQuery = { queryKey: ['mailbox'] as const, queryFn: () => apiGet<MailboxState>('/integrations/mailbox') }

export function authorizeMailbox(provider: MailboxProvider) {
  return apiPost<{ url: string }>(`/integrations/mailbox/${provider}/authorize`)
}

export function disconnectMailbox(provider: MailboxProvider) {
  return apiDelete<MailboxState>(`/integrations/mailbox/${provider}`)
}

export function testMailbox(provider: MailboxProvider) {
  return apiPost<{ sent_to: string }>(`/integrations/mailbox/${provider}/test`)
}

export function syncMailbox(provider: MailboxProvider) {
  return apiPost<{ looked: number; recorded: number }>(`/integrations/mailbox/${provider}/sync`)
}
