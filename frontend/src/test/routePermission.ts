import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * `RoutePermission::for()` in TypeScript: which permission the API asks for a request. The area table is read
 * from the PHP itself, so a new area on the server is known here the day it is added; the verb rules are
 * ported by hand, and `roleSweep.test.tsx` checks the area table against the file.
 */
const php = readFileSync(resolve(process.cwd(), '../backend/app/Domain/Access/RoutePermission.php'), 'utf8')

const OPEN = Array.from((php.match(/private const OPEN = \[([\s\S]*?)\];/)?.[1] ?? '').matchAll(/'([^']+)'/g)).map((m) => m[1])

const AREA_PAIRS = Array.from(php.slice(php.indexOf('private const AREAS')).split(']')[0].matchAll(/'([a-z-]+)' => '([a-z_]+)'/g)).map((m) => [m[1], m[2]] as const)
const AREAS = new Map<string, string>(AREA_PAIRS)

const STATE_WORDS = ['sync', 'run', 'generate', 'test', 'commission', 'simulate', 'process', 'convert', 'confirm', 'cancel', 'extend', 'release', 'transition', 'outcome', 'assign', 'status', 'temperature', 'interest', 'contact', 'notes', 'messages', 'emails', 'merge', 'pause', 'resume', 'stop', 'reschedule', 'share', 'send', 'duplicate', 'operate', 'email']

function of(method: string, rawPath: string): string | null {
  const path = rawPath.replace(/^\/?(api\/v1\/)?/, '').replace(/\/+$/, '')

  if (OPEN.some((open) => path === open || path.startsWith(`${open}/`))) return ''

  const segments = path.split('/')
  let area = AREAS.get(segments[0]) ?? null
  const last = segments[segments.length - 1]

  if (segments[0] === 'projects' && segments[2]) {
    area = ({ thresholds: 'automation', scoring: 'automation', 'automation-pack': 'automation', questions: 'automation', properties: 'properties', 'lead-sources': 'tracking' } as Record<string, string>)[segments[2]] ?? 'projects'
  }

  if (path === 'users/assignable') area = 'leads'
  if (segments[0] === 'leads' && segments[1] === 'saved-views') area = 'leads'
  if (segments[0] === 'tracking' && ['health', 'attribution'].includes(segments[1] ?? '')) area = 'analytics'
  if (area === null) return null
  if (segments[0] === 'work') return 'leads.execute'

  const verb = method.toUpperCase()
  let action: string

  if (verb === 'GET' && last === 'export') action = 'export'
  else if (verb === 'GET' || verb === 'HEAD') action = 'view'
  else if (verb === 'POST' && ['audience', 'preview'].includes(last)) action = 'view'
  else if (verb === 'DELETE') action = 'disable'
  else if (verb === 'POST' && segments[0] === 'conversions' && last === 'retry') action = 'execute'
  else if (['approve', 'reject'].includes(last)) action = 'approve'
  else if (area === 'reports_share' && ['revoke', 'regenerate', 'email'].includes(last)) action = 'share'
  else if (verb === 'POST' && area === 'leads' && segments[0] === 'leads' && segments.length === 1) action = 'create'
  else if (verb === 'POST' && STATE_WORDS.includes(last)) action = area === 'leads' ? 'execute' : ['visits', 'reservations'].includes(area) ? 'edit' : 'execute'
  else if (verb === 'POST' && area === 'leads') action = 'execute'
  else if (verb === 'POST') action = 'create'
  else action = 'edit'

  return `${area}.${action}`
}

/**
 * What the controllers refuse beyond the matrix (read from InboxController, CommunicationsController, InsightController,
 * DataQualityController, RepPerformanceController, TestLeadController): the paths a client or a broker is never given, and the few
 * that need one more right. Returns the reason a request is refused, or null.
 */
function beyondMatrix(user: { role: string; permissions: string[]; external: boolean; seesAll: boolean }, method: string, rawPath: string): string | null {
  const path = rawPath.replace(/^\/?(api\/v1\/)?/, '').replace(/\/+$/, '')
  const first = path.split('/')[0]
  const has = (p: string) => user.permissions.includes(p)

  if (user.external && (first === 'inbox' || first === 'communications')) return 'external role'
  if (path === 'insights/recommendations' && !(user.seesAll && !user.external)) return 'team read, not for a rep or an outsider'
  if (path === 'reports/sales-performance' && (!has('leads.export') || user.external)) return 'needs leads.export, not for an outsider'
  if (first === 'data-quality' && method.toUpperCase() === 'GET' && !has('leads.export')) return 'needs leads.export'
  if (path === 'onboarding/checklist' && !has('users.view')) return 'needs users.view'

  return null
}

/** `RoutePermission::alsoGrantedBy()`: the reads and previews `automation.view` opens besides the area's own permission. Read from the PHP. */
/** Reads one `$name = [ ... ];` list out of the PHP. A list it cannot find or that comes back empty stops the suite: silence here would let a path through unchecked. */
const list = (name: string): string[] => {
  const body = php.match(new RegExp(`\\$${name} = \\[([\\s\\S]*?)\\];`))?.[1]
  if (body === undefined) throw new Error(`RoutePermission.php no longer declares $${name}: routePermission.ts cannot read what automation.view opens`)
  const items = Array.from(body.matchAll(/'([^']+)'/g)).map((m) => m[1])
  if (items.length === 0) throw new Error(`RoutePermission.php declares $${name} with nothing in it`)
  return items
}
const READS = list('reads')
const PREVIEWS = list('previews')

function alsoGrantedBy(method: string, rawPath: string): string[] {
  const path = rawPath.replace(/^\/?(api\/v1\/)?/, '').replace(/\/+$/, '')
  const verb = method.toUpperCase()
  const ok = ((verb === 'GET' || verb === 'HEAD') && (READS.includes(path) || /^message-campaigns\/[0-9a-f-]{36}\/report$/.test(path))) || (verb === 'POST' && PREVIEWS.includes(path))
  if ((verb === 'GET' || verb === 'HEAD') && path === 'settings/qualification-rules') return ['leads.execute']
  return ok ? ['automation.view'] : []
}

export const requiredPermission = { of, beyondMatrix, alsoGrantedBy, alsoGrantedLists: { reads: READS, previews: PREVIEWS }, areas: AREA_PAIRS.map(([k, v]) => `${k}=${v}`) }
