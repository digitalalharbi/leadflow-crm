/**
 * Every route the router declares (`src/App.tsx`), as the design sweep opens it. The unit test
 * `src/routerInventory.test.ts` reads App.tsx and fails when a route is missing here, so a page added to the router
 * without being swept cannot slip in. A `:param` route is swept with the first real id the fixtures hold.
 */
export const PUBLIC_ROUTES = [
  '/login', '/forgot-password', '/verify-email', '/platform/login', '/', '/features', '/journey', '/vision', '/privacy', '/terms',
  '/data-deletion', '/security', '/insights', '/pricing', '/signup', '/contact', '/about',
]

export const WORKSPACE_ROUTES = [
  '/dashboard', '/my-day', '/work', '/data-quality', '/automation', '/leads', '/pipeline', '/campaigns', '/tracking', '/audit', '/partners',
  '/visits', '/agents', '/creatives', '/inbox', '/tasks', '/follow-ups', '/companies', '/projects', '/reports', '/emails', '/integrations',
  '/readiness', '/access', '/users', '/settings', '/settings/profile', '/notifications', '/connect/authorize',
]

/** The owner's console (a platform session): `/platform` and one address per section, swept once each, plus one company page. */
export const PLATFORM_SECTIONS = ['companies', 'services', 'usage', 'business', 'plans', 'apps', 'settings', 'support', 'audit', 'security', 'queues']
export const PLATFORM_ROUTES = ['/platform', ...PLATFORM_SECTIONS.map((section) => `/platform/${section}`)]
export const PLATFORM_PATTERNS = ['/platform', '/platform/:section', '/platform/companies/:id']

/** Routes with a parameter, swept with an id read from the fixtures: [route pattern, how to find the id]. */
export const PARAM_ROUTES: { pattern: string; resource: 'leads' | 'projects' | 'campaigns' | 'forms' | 'insights'; build: (id: string) => string }[] = [
  { pattern: '/leads/:id', resource: 'leads', build: (id) => `/leads/${id}` },
  { pattern: '/projects/:id', resource: 'projects', build: (id) => `/projects/${id}` },
  { pattern: '/campaigns/:id', resource: 'campaigns', build: (id) => `/campaigns/${id}` },
  { pattern: '/tracking/forms/:id', resource: 'forms', build: (id) => `/tracking/forms/${id}` },
]

/** Routes that need a token the fixtures cannot hold, a redirect, or a platform session: swept elsewhere or not a screen. */
export const NOT_SWEPT = [
  '/invite/:token', '/i/:token', '/set-password/:token', '/reset-password', '/accept-invite', '/welcome', '/insights/:slug', '/p/:token', '/l/:token',
  '/reports/share/:token', '/r/:token', '/dev/design-system', '*',
  // A company's id comes from the workspace's own companies, which the fixtures do not seed; covered by CompanyDetail.test.tsx.
  '/companies/:id',
  // A source page is opened by its fixed key (website, external_crm, qr, api_key) from /integrations; swept by roleSweep.test.tsx and NonAdSources tests.
  '/integrations/sources/:key',
  // An ad is opened by its platform and its id there, which the fixtures do not seed; swept by roleSweep.test.tsx.
  '/ads/:source/:adId',
]
