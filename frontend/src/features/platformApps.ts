import type { CapabilityRow } from '@/features/integrationCapabilities'

export type AppCheckCode = 'accepted' | 'rejected' | 'incomplete' | 'unchecked' | 'unreachable'
export type ChecklistKind = 'app' | 'scopes' | 'review' | 'testmode' | 'quota' | 'lifetime' | 'redirect' | 'access'
export type WorkspaceState = 'connected' | 'reconnect' | 'error' | 'idle'

export interface AppKey {
  key: string
  type: 'text' | 'secret' | 'bool' | 'int'
  source: 'console' | 'server' | 'unset'
  configured: boolean
  /** Last four characters of an app id behind a mark: the id itself never comes back. */
  mask: string | null
  /** Only for settings that are neither a secret nor an id (a directory name, a project number). */
  value: string | number | boolean | null
  required: boolean
}

export interface ChecklistLine {
  kind: ChecklistKind
  key: string
  /** The provider's own page did not state this: the screen says "verify with provider". */
  verify: boolean
}

/** The status board's vocabulary: where a provider stands, from what the console holds right now. */
export type ProviderStatus = 'AWAITING_CREDENTIALS' | 'AWAITING_PROVIDER_APPROVAL' | 'READY_TO_CONNECT' | 'CLOSED' | 'PER_WORKSPACE'

export type AppState = 'missing' | 'awaiting_review' | 'ready' | 'per_workspace'

export interface AppRotation { at: string; by: string | null; keys: string[]; reapproved: number }

export interface AppWorkspaces {
  total: number
  connected: number
  reconnect: number
  error: number
  /** The newest failure among the workspaces, with anything key-like already removed on the server. */
  last_error: { text: string; workspace: string; at: string | null } | null
  workspaces: Array<{ name: string; state: WorkspaceState; at: string | null }>
}

/** One provider's app, as the platform console shows it. */
export interface ProviderApp {
  provider: string
  mark: string
  group: string | null
  per_workspace: boolean
  testable: boolean
  ready: boolean
  state: AppState
  status?: ProviderStatus
  /** Where the provider's own review stands; null for an app that needs none. */
  review: { key: string; value: 'submitted' | 'approved' | null } | null
  rotations: AppRotation[]
  missing: string[]
  keys: AppKey[]
  addresses: Record<string, string[]>
  checklist: ChecklistLine[]
  owner_actions: string[]
  last_check: { code: AppCheckCode; at: string } | null
  capabilities: CapabilityRow | null
  workspaces: AppWorkspaces
}

/** Settings groups whose keys now live on the provider screens, not in the general settings tabs. */
export const APP_GROUPS = ['meta', 'tiktok', 'snapchat', 'linkedin', 'x', 'google', 'mailbox'] as const

/** i18n keys cannot hold dots, so `meta.app_id` is looked up as `meta_app_id`. */
export const settingLabelKey = (key: string) => key.replaceAll('.', '_')

/** A platform service that is not an OAuth app (the mail that sends system notifications). */
export interface PlatformService {
  service: 'mail' | 'ai'
  state: 'missing' | 'ready'
  status?: ProviderStatus
  missing: string[]
  keys: AppKey[]
  /** The AI service only: this month's counts across all workspaces. */
  usage?: { calls: number; workspaces: number; input_tokens: number; output_tokens: number }
}
