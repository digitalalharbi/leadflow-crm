import { Component, type ComponentType, type ReactNode } from 'react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, render, renderHook, waitFor } from '@testing-library/react'
import { AxiosError, type InternalAxiosRequestConfig } from 'axios'
import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import app from '@/App.tsx?raw'
import { http } from '@/lib/api'
import { hasAny, seesPage } from '@/lib/permissions'
import { can, useAuth } from '@/stores/auth'
import type { Feature, User } from '@/types/api'
import builtIn from './rolePermissions.json'
import { useNavigation } from '@/components/layout/navigation'
import { requiredPermission } from './routePermission'

/**
 * Every screen, for every role: no request the server would refuse.
 *
 * The router decides who may open a screen (`RequirePermission`); the server decides who may read what
 * the screen asks for (`RoutePermission.php`, ported in `routePermission.ts` and checked against the PHP).
 * A screen whose permission is looser than one of its first requests shows a role a page of 403s, so this
 * opens each screen the router lets a role in, answers 403 to whatever that role could not read, and fails
 * on the first one. The data in the answers is empty on purpose: only the requests are being watched.
 */

const PAGES: Record<string, { sample: string; load: () => Promise<ComponentType> }> = {
  '/dashboard': { sample: '/dashboard', load: async () => (await import('@/pages/Dashboard')).DashboardPage },
  '/my-day': { sample: '/my-day', load: async () => (await import('@/pages/MyDay')).MyDayPage },
  '/work': { sample: '/work', load: async () => (await import('@/pages/Work')).WorkPage },
  '/data-quality': { sample: '/data-quality', load: async () => (await import('@/pages/DataQuality')).DataQualityPage },
  '/automation': { sample: '/automation', load: async () => (await import('@/pages/Automation')).AutomationPage },
  '/leads': { sample: '/leads', load: async () => (await import('@/pages/Leads')).LeadsPage },
  '/leads/:id': { sample: '/leads/00000000-0000-4000-8000-000000000001', load: async () => (await import('@/pages/LeadDetail')).LeadDetailPage },
  '/pipeline': { sample: '/pipeline', load: async () => (await import('@/pages/Pipeline')).PipelinePage },
  '/campaigns': { sample: '/campaigns', load: async () => (await import('@/pages/Campaigns')).CampaignsPage },
  '/tracking': { sample: '/tracking', load: async () => (await import('@/pages/Tracking')).TrackingPage },
  '/audit': { sample: '/audit', load: async () => (await import('@/pages/Audit')).AuditPage },
  '/partners': { sample: '/partners', load: async () => (await import('@/pages/Partners')).PartnersPage },
  '/visits': { sample: '/visits', load: async () => (await import('@/pages/Visits')).VisitsPage },
  '/agents': { sample: '/agents', load: async () => (await import('@/pages/Agents')).AgentsPage },
  '/creatives': { sample: '/creatives', load: async () => (await import('@/pages/Creatives')).CreativesPage },
  '/campaigns/:id': { sample: '/campaigns/00000000-0000-4000-8000-000000000001', load: async () => (await import('@/pages/CampaignDetail')).CampaignDetailPage },
  '/ads/:source/:adId': { sample: '/ads/meta/A1', load: async () => (await import('@/pages/AdAnalysis')).AdAnalysisPage },
  '/inbox': { sample: '/inbox', load: async () => (await import('@/pages/Inbox')).InboxPage },
  '/tasks': { sample: '/tasks', load: async () => (await import('@/pages/TasksBoard')).TasksBoardPage },
  '/follow-ups': { sample: '/follow-ups', load: async () => (await import('@/pages/FollowUps')).FollowUpsPage },
  '/companies': { sample: '/companies', load: async () => (await import('@/pages/Companies')).CompaniesPage },
  '/companies/:id': { sample: '/companies/00000000-0000-4000-8000-000000000001', load: async () => (await import('@/pages/CompanyDetail')).CompanyDetailPage },
  '/projects': { sample: '/projects', load: async () => (await import('@/pages/Projects')).ProjectsPage },
  '/projects/:id': { sample: '/projects/00000000-0000-4000-8000-000000000001', load: async () => (await import('@/pages/ProjectDetail')).ProjectDetailPage },
  '/reports': { sample: '/reports', load: async () => (await import('@/pages/Reports')).ReportsPage },
  '/emails': { sample: '/emails', load: async () => (await import('@/pages/Emails')).EmailsPage },
  '/integrations': { sample: '/integrations', load: async () => (await import('@/pages/Integrations')).IntegrationsPage },
  '/integrations/sources/:key': { sample: '/integrations/sources/website', load: async () => (await import('@/pages/SourcePage')).default },
  '/access': { sample: '/access', load: async () => (await import('@/pages/Access')).AccessPage },
  '/users': { sample: '/users', load: async () => (await import('@/pages/Users')).UsersPage },
  '/settings': { sample: '/settings', load: async () => (await import('@/pages/Settings')).SettingsPage },
}

/** The tabs of /settings, each opened by its own address: what a role may read differs from tab to tab. */
const SETTINGS_TABS = ['general', 'branding', 'leads', 'scoring', 'qualify', 'alerts', 'approvals', 'delivery', 'privacy', 'subscription']

/** Routes the sweep does not open, and why. */
const SKIPPED: Record<string, string> = {
  '/tracking/forms/:id': 'the form builder reads one form by id; it is opened from the tracking screen, which is swept',
  '/connect/authorize': 'a public approval page with its own sign-in, not a screen of a role',
  '/readiness': 'the platform owner’s and the settings holder’s screen; swept by its own test',
}

let currentRole = ''

const internalOnly = new Set<string>()
for (const m of (app as string).matchAll(/<Route path="([^"]+)" element=\{<RequirePermission any=\{\[[^\]]*\]\} internal>/g)) internalOnly.add(m[1])

const routes = new Map<string, string[]>()
for (const m of (app as string).matchAll(/<Route path="([^"]+)" element=\{<RequirePermission any=\{\[([^\]]*)\]\}/g)) {
  routes.set(m[1], Array.from(m[2].matchAll(/'([^']+)'/g)).map((p) => p[1]))
}

const ALL_FEATURES = ['automations', 'tracking_hub', 'advanced_forms', 'attribution'] as unknown as Feature[]

/**
 * Roles a workspace builds in the matrix on /access: any selection of permissions, with the role name `custom`.
 * The server treats them like the built-in ones (the same table), so each is swept the same way: one that may
 * read a single area, that area beside the dashboard, everything it may read, and everything except leads.
 */
const AREAS = ['leads', 'visits', 'reservations', 'properties', 'projects', 'companies', 'campaigns', 'tracking', 'analytics', 'partners', 'reports_share', 'automation', 'integrations', 'users', 'settings', 'audit']
const VIEW_ALL = Object.keys(builtIn).length ? (builtIn as Record<string, string[]>).admin.filter((p) => p.endsWith('.view')) : []
const custom: Record<string, string[]> = {
  ...Object.fromEntries(AREAS.map((a) => [`custom: only ${a}`, [`${a}.view`]])),
  ...Object.fromEntries(AREAS.map((a) => [`custom: ${a} and dashboard`, ['dashboard.view', `${a}.view`]])),
  'custom: read everything': VIEW_ALL,
  'custom: everything but leads': (builtIn as Record<string, string[]>).admin.filter((p) => !p.startsWith('leads.')),
  'custom: leads work only': ['leads.view', 'leads.execute', 'leads.edit'],
  // A role marked "outside the company" on /access: the matrix may grant it everything, the server still refuses the working screens.
  'custom external: read everything': VIEW_ALL,
  'custom external: everything but leads': (builtIn as Record<string, string[]>).admin.filter((p) => !p.startsWith('leads.')),
  'custom external: leads work only': ['leads.view', 'leads.execute', 'leads.edit'],
}
const roles: Record<string, string[]> = { ...(builtIn as Record<string, string[]>), ...custom }

function userOf(role: string): User {
  return { id: 'u1', name: 'Test', email: 't@e2e.test', role: role.startsWith('custom') ? 'custom' : role, phone: null, avatar_url: null, is_active: true, permissions: roles[role], ...(role.startsWith('custom external') ? { external: true } : {}) } as unknown as User
}

class Quiet extends Component<{ children: ReactNode }, { failed: boolean }> {
  state = { failed: false }
  static getDerivedStateFromError() { return { failed: true } }
  render() { return this.state.failed ? null : this.props.children }
}

describe('the sweep reads the router', () => {
  it('knows every guarded screen, or says why it skips it', () => {
    expect(routes.size).toBeGreaterThan(25)
    const unknown = [...routes.keys()].filter((path) => !PAGES[path] && !SKIPPED[path])
    expect(unknown, 'a new guarded route needs an entry in PAGES (or SKIPPED, with the reason)').toEqual([])
  })

  it('reads what automation.view opens from the PHP, and says so loudly when it cannot', () => {
    expect(requiredPermission.alsoGrantedLists.reads).toEqual(expect.arrayContaining(['message-templates', 'messaging/delivery', 'communications/centre']))
    expect(requiredPermission.alsoGrantedLists.previews).toEqual(expect.arrayContaining(['message-templates/preview', 'message-campaigns/audience']))
    // The two lists that stay with leads.view are not in them.
    expect(requiredPermission.alsoGrantedLists.reads).not.toContain('email-messages')
    expect(requiredPermission.alsoGrantedLists.reads).not.toContain('messaging/delivery/leads')
    expect(requiredPermission.alsoGrantedBy('GET', '/email-messages')).toEqual([])
    expect(requiredPermission.alsoGrantedBy('GET', '/messaging/delivery/leads')).toEqual([])
    expect(requiredPermission.alsoGrantedBy('POST', '/message-templates/preview')).toEqual(['automation.view'])
  })

  it('keeps the ported permission table in step with RoutePermission.php', () => {
    const php = readFileSync(resolve(process.cwd(), '../backend/app/Domain/Access/RoutePermission.php'), 'utf8')
    const areas = Array.from(php.slice(php.indexOf('private const AREAS')).split(']')[0].matchAll(/'([a-z-]+)' => '([a-z_]+)'/g)).map((m) => `${m[1]}=${m[2]}`).sort()
    expect(areas.length).toBeGreaterThan(60)
    expect(requiredPermission.areas.sort()).toEqual(areas)
  })
})

describe('every role, every screen it may open', () => {
  const refused: string[] = []
  let calls: string[] = []

  beforeAll(() => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    if (process.env.SWEEP_LOG) vi.spyOn(console, 'info').mockImplementation((m: string) => process.stdout.write(`${m}\n`))
    http.defaults.adapter = async (config: InternalAxiosRequestConfig) => {
      const path = `/${(config.url ?? '').replace(/^\/+/, '').split('?')[0]}`
      const need = requiredPermission.of(config.method ?? 'get', path)
      const user = useAuth.getState().user
      calls.push(`${(config.method ?? 'get').toUpperCase()} ${path}`)
      const response = { data: { success: true, data: [], meta: {} }, status: 200, statusText: 'OK', headers: {}, config }
      const extra = user ? requiredPermission.beyondMatrix({ role: user.role, permissions: user.permissions ?? [], external: can.external(user), seesAll: can.seeAllLeads(user) }, config.method ?? 'get', path) : null
      if ((need && !hasAny(user, [need]) && !hasAny(user, requiredPermission.alsoGrantedBy(config.method ?? 'get', path))) || extra) {
        refused.push(`${currentRole}: ${(config.method ?? 'get').toUpperCase()} ${path} needs ${extra ?? need}`)
        throw new AxiosError('Forbidden', 'ERR_BAD_REQUEST', config, null, { ...response, status: 403, statusText: 'Forbidden', data: { success: false, message: 'Forbidden' } })
      }
      return response
    }
  })

  afterAll(() => vi.restoreAllMocks())

  it.each(Object.keys(roles))('%s opens no screen that asks for what the role cannot read', async (role) => {
    const user = userOf(role)
    currentRole = role
    useAuth.setState({ user, status: 'authenticated', isSuperAdmin: false, subscription: { plan: null, status: 'active', state: 'active', usable: true, trial_ends_at: null, subscription_ends_at: null, features: ALL_FEATURES, limits: { projects: null, leads_per_month: null, storage_mb: null }, seat_limit: null } })

    let opened = 0
    const found = new Set<string>()

    const visits = [...routes].flatMap(([path, any]) => path === '/settings'
      ? [[path, any, '/settings'] as const, ...SETTINGS_TABS.map((tab) => [path, any, `/settings?s=${tab}`] as const)]
      : [[path, any, PAGES[path]?.sample ?? ''] as const])

    for (const [path, any, sample] of visits) {
      const page = PAGES[path]
      if (!page || !hasAny(user, any) || !seesPage(user, page.sample) || (internalOnly.has(path) && can.external(user))) continue

      const Page = await page.load()
      const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 }, mutations: { retry: false } } })
      calls = []
      const before = refused.length

      await act(async () => {
        render(
          <QueryClientProvider client={queryClient}>
            <MemoryRouter initialEntries={[sample]}>
              <Quiet><Routes><Route path={path} element={<Page />} /></Routes></Quiet>
            </MemoryRouter>
          </QueryClientProvider>,
        )
        await new Promise((r) => setTimeout(r, 120))
      })

      if (process.env.SWEEP_LOG) console.info(`SWEEP ${role} ${path} ${new Set(calls).size} ${[...new Set(calls)].join(' ; ')}`)
      cleanup()
      queryClient.clear()
      opened += 1
      for (const line of refused.slice(before)) found.add(`${sample}  <-  ${line}`)
    }

    if (!role.startsWith('custom')) expect(opened, `${role} opens at least one screen`).toBeGreaterThan(0)
    expect([...found], `${role}: a screen asked for what the role cannot read`).toEqual([])
  }, 240_000)
})


describe('the menu, for every role', () => {
  it.each(Object.keys(roles))('%s is offered only screens it can open, and none that bounces', async (role) => {
    const user = userOf(role)
    useAuth.setState({ user, status: 'authenticated', isSuperAdmin: false, subscription: { plan: null, status: 'active', state: 'active', usable: true, trial_ends_at: null, subscription_ends_at: null, features: ALL_FEATURES, limits: { projects: null, leads_per_month: null, storage_mb: null }, seat_limit: null } })
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } })
    const { result } = renderHook(() => useNavigation(), { wrapper: ({ children }: { children: ReactNode }) => <QueryClientProvider client={queryClient}><MemoryRouter>{children}</MemoryRouter></QueryClientProvider> })
    // A custom role that reads one area with no screen of its own (properties, shared reports) is offered nothing.
    if (!role.startsWith('custom')) await waitFor(() => expect(result.current.all.length).toBeGreaterThan(0))

    const bounced: string[] = []
    const offered = new Set([...result.current.all, ...result.current.tabs, ...result.current.primary].map((i) => i.to))

    for (const to of offered) {
      const guard = routes.get(to)
      if (guard === undefined) { if (to !== '/settings' && to !== '/dashboard') bounced.push(`${to}: no guarded route`); continue }
      if (!hasAny(user, guard) || !seesPage(user, to) || (internalOnly.has(to) && can.external(user))) bounced.push(`${to}: the route refuses ${role}`)
    }

    expect(bounced).toEqual([])
    cleanup()
  })
})
