/*
 * The API answers sign-in, invitation and password-link failures in English. The sign-in journey is the first thing
 * a new person reads, so those answers are looked up here and shown in the reader's language. Anything not listed is
 * shown as the server sent it, exactly as before.
 */

const EXACT: Record<string, string> = {
  'These credentials do not match our records.': 'server.badCredentials',
  'This account has been deactivated.': 'server.deactivated',
  'This organisation has been suspended.': 'server.suspended',
  'That code is not valid.': 'server.badCode',
  'That is not the password of your account.': 'server.wrongPassword',
  'The current password is incorrect.': 'server.wrongCurrentPassword',
  'You are already on this team.': 'server.alreadyMember',
  'This link has expired or was already used.': 'server.linkUsed',
  'This link has expired or is not valid.': 'server.linkInvalid',
}

/** Laravel's own validation sentences, by shape: the field name varies, the meaning does not. */
const PATTERNS: [RegExp, string][] = [
  [/^The .+ field is required\.$/, 'server.required'],
  [/^The .+ field must be a valid email address\.$/, 'server.email'],
  [/^The .+ field must be at least (\d+) characters\.$/, 'server.min'],
  [/^The .+ field confirmation does not match\.$/, 'server.confirmed'],
  [/^Too many (login )?attempts/i, 'server.throttled'],
]

export interface ServerMessage { key: string; params: Record<string, string> }

export function serverMessageKey(message: string): ServerMessage | null {
  const exact = EXACT[message.trim()]
  if (exact) return { key: exact, params: {} }

  for (const [pattern, key] of PATTERNS) {
    const match = pattern.exec(message.trim())
    if (match) return { key, params: match[1] ? { min: match[1] } : {} }
  }

  return null
}

/** Translate one server sentence with `t`, falling back to the sentence itself. */
export function translateServerMessage(message: string, t: (key: string, options?: Record<string, unknown>) => string): string {
  const known = serverMessageKey(message)
  return known ? t(known.key, { ...known.params, defaultValue: message }) : message
}
