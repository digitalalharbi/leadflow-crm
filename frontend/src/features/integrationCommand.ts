import { apiGet } from '@/lib/api'
import { ApiError } from '@/lib/apiError'
import { fromHub, type ConnState } from '@/features/connState'
import type { HubChannel, HubFailure } from '@/features/integrationHub'
import { percentOf } from '@/components/boards/boardMath'

/**
 * The integrations centre's logic, in one place so the header, the cards, the drawer and the log all count the same way.
 * Nothing here talks to the server.
 */

/** Whose problem a failure is. Never "failed" on its own. */
export const FAILURE_CATEGORIES = ['credential', 'permission', 'timeout', 'provider', 'server', 'data', 'unknown'] as const
export type FailureCategory = (typeof FAILURE_CATEGORIES)[number]

/** What a person does about each: the safe, non-sensitive next step. */
export const CATEGORY_FIX: Record<FailureCategory, 'reconnect' | 'ask_owner' | 'retry' | 'wait' | 'map' | 'open'> = {
  credential: 'reconnect',
  permission: 'ask_owner',
  timeout: 'retry',
  provider: 'wait',
  server: 'retry',
  data: 'map',
  unknown: 'open',
}

export const CATEGORY_COLOR: Record<FailureCategory, string> = {
  credential: 'var(--color-danger)',
  permission: 'var(--color-danger)',
  timeout: 'var(--color-warning)',
  provider: 'var(--color-warning)',
  server: 'var(--chart-1)',
  data: 'var(--chart-3, var(--color-warning))',
  unknown: 'var(--color-ink-subtle)',
}

export function categoryOf(failure: Pick<HubFailure, 'group'> & { category?: string }): FailureCategory {
  if (failure.category && (FAILURE_CATEGORIES as readonly string[]).includes(failure.category)) return failure.category as FailureCategory

  return ({ auth: 'credential', limit: 'provider', network: 'timeout', data: 'data', other: 'unknown' } as const)[failure.group]
}

/**
 * A request that did not come back, named the same way as a provider failure, so the page can say "the server is slow" or "you are not
 * allowed" instead of one sentence for everything.
 */
export function categoryOfRequest(error: unknown): FailureCategory {
  if (!(error instanceof ApiError)) return 'unknown'
  if (error.status === 401) return 'credential'
  if (error.status === 403) return 'permission'
  if (error.status === 429) return 'provider'
  if (error.status >= 500) return 'server'
  if (error.status === 0) return error.message === 'timeout' ? 'timeout' : 'server'
  if (error.status === 422) return 'data'

  return 'unknown'
}

export interface FailureBuckets { category: FailureCategory; count: number }

export function bucketFailures(failures: HubFailure[]): FailureBuckets[] {
  return FAILURE_CATEGORIES
    .map((category) => ({ category, count: failures.filter((f) => categoryOf(f) === category).reduce((n, f) => n + Math.max(1, f.count), 0) }))
    .filter((b) => b.count > 0)
}

/** The channel as one of the shared seven connection words, so it reads like the owner's console. */
export function channelState(channel: HubChannel): ConnState {
  if (channel.status !== null) return fromHub(channel.status)
  if (channel.paused) return 'paused'
  if (channel.tone === 'ok') return 'connected'
  if (channel.tone === 'error') return 'error'
  if (channel.tone === 'warn') return 'idle'

  return channel.tone === 'paused' ? 'paused' : 'idle'
}

/** Connected is a claim; receiving is a fact. A channel is "receiving" only when rows really came in and nothing is failing. */
export function isReceiving(channel: HubChannel): boolean {
  return channelState(channel) === 'connected' && (channel.rows_in ?? 0) > 0 && channel.failed === 0
}

export const CHANNEL_GROUPS = {
  ads: ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x'],
  sources: ['google_sheets', 'generic_webhook', 'landing_form', 'webhook_out'],
  messaging: ['whatsapp', 'email', 'mailbox', 'calls'],
} as const
export type ChannelGroup = keyof typeof CHANNEL_GROUPS | 'other'

export function groupOf(key: string): ChannelGroup {
  for (const group of Object.keys(CHANNEL_GROUPS) as Array<keyof typeof CHANNEL_GROUPS>) {
    if ((CHANNEL_GROUPS[group] as readonly string[]).includes(key)) return group
  }

  return 'other'
}

/** Channels whose configuration belongs to the owner or a delegated admin: a sales rep never sees their numbers, mailboxes or keys. */
export const OWNER_ONLY = ['whatsapp', 'email', 'mailbox', 'calls'] as const

export const AD_KEYS = CHANNEL_GROUPS.ads as readonly string[]

export interface CommandSummary {
  total: number
  connected: number
  receiving: number
  /** Percent of configured channels that are really receiving; null while nothing is configured. */
  readiness: number | null
  lastSuccessAt: string | null
  received: number | null
  failed: number
  unmapped: number
  attention: number
  /** Channels waiting for the owner's platform keys: ONE shared state, counted by the server (null on an older server). */
  waitingOwner: number | null
}

export function summarize(
  channels: HubChannel[],
  hub: { received: number | null; lastReceivedAt: string | null },
  unmapped: number,
  waitingOwner: number | null = null,
): CommandSummary {
  const connected = channels.filter((c) => channelState(c) === 'connected')
  const receiving = channels.filter(isReceiving)
  const failed = channels.reduce((n, c) => n + c.failed, 0)
  const last = [hub.lastReceivedAt, ...channels.map((c) => c.last_sync_at)].filter((v): v is string => Boolean(v)).toSorted().at(-1) ?? null

  return {
    total: channels.length,
    connected: connected.length,
    receiving: receiving.length,
    readiness: percentOf(receiving.length, connected.length),
    lastSuccessAt: last,
    received: hub.received,
    failed,
    unmapped,
    attention: failed + unmapped,
    waitingOwner,
  }
}

/** Failed rows of one channel, grouped by the category they belong to, worst first. */
export function failuresOf(failures: HubFailure[], channel: string): HubFailure[] {
  return failures.filter((f) => f.channel === channel)
}

/** The category that explains a card's state: the one with the most failures, else the card's own error text. */
export function dominantCategory(failures: HubFailure[], error: string | null): FailureCategory | null {
  const buckets = bucketFailures(failures).toSorted((a, b) => b.count - a.count)
  if (buckets[0]) return buckets[0].category

  return error ? categoryOfText(error) : null
}

/** The same sorting the server does for a stored reason, for a text the page only has as text (a log line, a card's last error). */
export function categoryOfText(text: string): FailureCategory {
  const e = text.toLowerCase()

  if (/403|permission|denied|scope|forbidden/.test(e)) return 'permission'
  if (/401|token|expired|unauthor|oauth|reconnect|revoked|credential/.test(e)) return 'credential'
  if (/timeout|timed out/.test(e)) return 'timeout'
  if (/\b5\d\d\b|internal|server error/.test(e)) return 'server'
  if (/phone|mapping|invalid|required|missing|duplicate|validation|format/.test(e)) return 'data'

  return 'provider'
}

export interface AttributionCoverageView {
  days: number
  window_days: number
  total: { eligible: number; evidenced: number; verified: number; inferred: number; unattributed: number; percent: number | null }
  channels: Array<{ channel: string; eligible: number; verified: number; inferred: number; unattributed: number; percent: number | null }>
  campaigns: Array<{ channel: string; campaign: string; leads: number; verified: number; inferred: number }>
  reasons: Array<{ reason: string; leads: number }>
  not_evaluated: number
  /** What the accepted leads became (opportunity = qualified or past it); absent on an older server. */
  stages?: { opportunity: number; won: number }
}

export const attributionQuery = (days: number, projectId: string | null) => ({
  queryKey: ['attribution-coverage', days, projectId] as const,
  queryFn: () => apiGet<AttributionCoverageView>('/tracking/attribution/coverage', { days, ...(projectId ? { project_id: projectId } : {}) }),
  staleTime: 60_000,
  retry: 1,
})

/** What each channel can do, read from how it connects: the card shows these as marks, never as a paragraph. */
export type Capability = 'oauth' | 'forms' | 'pull' | 'push' | 'history'

export function capabilitiesOf(key: string): Capability[] {
  if (key === 'x') return ['oauth', 'pull']
  if ((AD_KEYS as readonly string[]).includes(key)) return ['oauth', 'forms', 'pull', 'history']
  if (key === 'google_sheets') return ['oauth', 'pull', 'history']
  if (key === 'generic_webhook' || key === 'landing_form') return ['push']
  if (key === 'whatsapp' || key === 'email' || key === 'mailbox') return ['push', 'pull']

  return []
}

export type ReasonKey = 'appMissing' | 'tokenExpired' | 'reauth' | 'scopes' | 'expiring' | 'backoff' | 'paused'

/**
 * Why a channel is not working, from what the hub actually tracks and nothing else: the owner has not registered the platform app,
 * the grant ended (a date the platform gave), the platform asked us to re-approve, the grant ends soon, we are waiting out a retry,
 * or a person paused it. A failure's own category is separate (the failures drawer). Null when nothing tracked explains it.
 */
export function reasonOf(channel: HubChannel, now: number = Date.now()): { key: ReasonKey; at: string | null; detail?: string } | null {
  if (channel.status === 'awaiting_credentials' && channel.oauth_available === false) return { key: 'appMissing', at: null }
  if (channel.status === 'reconnect') {
    return channel.expires_at !== null && Date.parse(channel.expires_at) <= now ? { key: 'tokenExpired', at: channel.expires_at } : { key: 'reauth', at: null }
  }
  // The names the person did not grant in the platform's dialog, as the server recorded them at approval; null/absent means unknown, never "none".
  if (channel.missing_scopes && channel.missing_scopes.length > 0) return { key: 'scopes', at: null, detail: channel.missing_scopes.join('، ') }
  if (channel.status === 'expiring') return { key: 'expiring', at: channel.expires_at }
  if (channel.status === 'backing_off') return { key: 'backoff', at: channel.backing_off_until }
  if (channel.status === 'paused' || channel.paused) return { key: 'paused', at: null }

  return null
}
