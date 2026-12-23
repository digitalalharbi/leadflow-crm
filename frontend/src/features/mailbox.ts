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

/** How a connection is doing: what a person needs to see at a glance, never a token. */
export interface MailboxHealth {
  /** When the current access token runs out. It renews by itself while the grant stands. */
  token_expires_at: string | null
  renewable: boolean
  last_synced_at: string | null
  /** Set while reading is backing off after a failure. */
  next_attempt_at: string | null
  failures: number
  replies_today: number
  bounces_today: number
  sends_today: number
}

/** One connected account: the workspace's shared mailbox or a person's own. */
export interface MailboxConnection {
  id: string
  provider: MailboxProvider
  address: string | null
  kind: 'workspace' | 'personal'
  owner: { id: string; name: string } | null
  connected: boolean
  status: string
  needs_reconnect: boolean
  last_error: string | null
  replies: number
  sends: number
  health: MailboxHealth
}

export interface MailboxState {
  providers: MailboxRow[]
  /** The one mailbox email currently leaves from, if any. */
  active: MailboxProvider | null
  /** Every connected account of the workspace, people's own included. */
  mailboxes?: MailboxConnection[]
}

/** A mailbox a person may send from: the workspace's and their own. */
export interface SendingMailbox {
  id: string
  provider: MailboxProvider
  address: string
  kind: 'workspace' | 'personal'
  /** Where it goes when nothing is chosen. */
  default: boolean
}

export interface MyMailboxes {
  mailboxes: SendingMailbox[]
  /** Providers the person can connect for themselves (empty once they have their own). */
  can_connect: MailboxProvider[]
  mine: MailboxConnection[]
}

export const myMailboxesQuery = { queryKey: ['my-mailboxes'] as const, queryFn: () => apiGet<MyMailboxes>('/email/mailboxes'), staleTime: 60_000 }

export function authorizePersonalMailbox(provider: MailboxProvider) {
  return apiPost<{ url: string }>(`/email/mailboxes/${provider}/authorize`)
}

export function disconnectConnection(id: string, own = false) {
  return apiDelete<unknown>(own ? `/email/mailboxes/${id}` : `/integrations/mailbox/connections/${id}`)
}

export function testConnection(id: string) {
  return apiPost<{ sent_to: string }>(`/integrations/mailbox/connections/${id}/test`)
}

export function syncConnection(id: string, own = false) {
  return apiPost<{ looked: number; recorded: number; bounced?: number }>(own ? `/email/mailboxes/${id}/sync` : `/integrations/mailbox/connections/${id}/sync`)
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
  return apiPost<{ looked: number; recorded: number; bounced?: number }>(`/integrations/mailbox/${provider}/sync`)
}
