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

export interface AppWorkspaces {
  total: number
  connected: number
  reconnect: number
  error: number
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
export const APP_GROUPS = ['meta', 'tiktok', 'snapchat', 'linkedin', 'google', 'mailbox'] as const

/** i18n keys cannot hold dots, so `meta.app_id` is looked up as `meta_app_id`. */
export const settingLabelKey = (key: string) => key.replaceAll('.', '_')
