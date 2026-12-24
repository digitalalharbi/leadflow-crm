import type { HubStatus } from '@/features/integrationHub'
import type { AppState, ProviderStatus, WorkspaceState } from '@/features/platformApps'
import type { CapabilityStatus } from '@/features/integrationCapabilities'

/**
 * The one vocabulary every connection screen speaks: the platform owner's provider apps, a workspace's ad accounts,
 * lead sources, mailboxes, sheets and webhooks. Seven words, never a sentence. Each screen used to carry its own list
 * (hub status, provider status, app state, workspace state, capability status); they all map into these.
 */
export const CONN_STATES = ['connected', 'awaiting_credentials', 'awaiting_provider_approval', 'reconnect', 'error', 'idle', 'paused'] as const
export type ConnState = (typeof CONN_STATES)[number]

/** Worst first: what a board sorts by, and what a roll-up of several connections shows. */
export const CONN_SEVERITY: Record<ConnState, number> = {
  error: 0,
  reconnect: 1,
  awaiting_credentials: 2,
  awaiting_provider_approval: 3,
  idle: 4,
  paused: 5,
  connected: 6,
}

export type ConnTone = 'good' | 'warn' | 'bad' | 'wait' | 'neutral'

export const CONN_TONE: Record<ConnState, ConnTone> = {
  connected: 'good',
  awaiting_credentials: 'warn',
  awaiting_provider_approval: 'wait',
  reconnect: 'warn',
  error: 'bad',
  idle: 'neutral',
  paused: 'neutral',
}

/** Whose move it is: the person looking, the platform owner, the provider, or nobody. Drives the "required" box. */
export const CONN_OWNER: Record<ConnState, 'you' | 'owner' | 'provider' | 'none'> = {
  connected: 'none',
  awaiting_credentials: 'owner',
  awaiting_provider_approval: 'provider',
  reconnect: 'you',
  error: 'you',
  idle: 'you',
  paused: 'you',
}

const HUB: Record<HubStatus, ConnState> = {
  connected: 'connected',
  expiring: 'reconnect',
  awaiting_credentials: 'awaiting_credentials',
  failing: 'error',
  backing_off: 'error',
  reconnect: 'reconnect',
  idle: 'idle',
  paused: 'paused',
}

const PROVIDER: Record<ProviderStatus, ConnState> = {
  AWAITING_CREDENTIALS: 'awaiting_credentials',
  AWAITING_PROVIDER_APPROVAL: 'awaiting_provider_approval',
  READY_TO_CONNECT: 'idle',
  CLOSED: 'paused',
  PER_WORKSPACE: 'idle',
}

const APP: Record<AppState, ConnState> = {
  missing: 'awaiting_credentials',
  awaiting_review: 'awaiting_provider_approval',
  ready: 'connected',
  per_workspace: 'idle',
}

const CAPABILITY: Record<CapabilityStatus, ConnState> = {
  VERIFIED: 'connected',
  IMPLEMENTED_NOT_VERIFIED: 'idle',
  AWAITING_CREDENTIALS: 'awaiting_credentials',
  BLOCKED_EXTERNAL: 'awaiting_provider_approval',
}

export const fromHub = (status: HubStatus | null | undefined): ConnState => (status ? HUB[status] : 'idle')
export const fromProvider = (status: ProviderStatus | null | undefined): ConnState => (status ? PROVIDER[status] : 'idle')
export const fromApp = (state: AppState): ConnState => APP[state]
export const fromWorkspace = (state: WorkspaceState): ConnState => state
export const fromCapability = (status: CapabilityStatus): ConnState => CAPABILITY[status]

/** A roll-up of many connections is as bad as its worst one; an empty set is "idle", never "connected". */
export function worstOf(states: ConnState[]): ConnState {
  if (states.length === 0) return 'idle'

  return states.reduce((worst, next) => (CONN_SEVERITY[next] < CONN_SEVERITY[worst] ? next : worst))
}

export function countStates(states: ConnState[]): Array<{ state: ConnState; count: number }> {
  return CONN_STATES.map((state) => ({ state, count: states.filter((s) => s === state).length })).filter((row) => row.count > 0)
}

/** The design system's tone for a state, so a BoardCard and a StatePill never disagree about a colour. */
export const CONN_VISUAL_TONE: Record<ConnState, 'good' | 'warn' | 'bad' | 'neutral' | 'brand'> = {
  connected: 'good',
  awaiting_credentials: 'warn',
  awaiting_provider_approval: 'brand',
  reconnect: 'warn',
  error: 'bad',
  idle: 'neutral',
  paused: 'neutral',
}
