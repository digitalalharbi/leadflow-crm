import {
  BarChart3, Building2, ListChecks, Columns3, LayoutDashboard, Network, Plug, Rocket, Settings,
  ShieldCheck, Target, Users2, CalendarClock, CalendarCheck, Inbox, Contact2, Workflow, Megaphone, Bot, Radar, HandCoins, ScrollText, Mail,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'
import { seesPage } from '@/lib/permissions'
import { can, entitled, useAuth } from '@/stores/auth'

export interface NavItem {
  to: string
  labelKey: string
  Icon: LucideIcon
  badge?: number
}

export interface Navigation {
  /** The few destinations in the floating header's pill track. */
  primary: NavItem[]
  /** Every destination, grouped for the icon rail. */
  groups: NavItem[][]
  /** The name of each group, in the same order; empty where a group needs none. */
  headings: string[]
  /** Settings sits apart, at the foot of the rail. */
  settings: NavItem | null
  /** Flat, for the phone drawer. */
  all: NavItem[]
  /** The phone's tab bar: this person's own day, from what they may open. */
  tabs: NavItem[]
}

const SALES_TABS = ['/my-day', '/leads', '/follow-ups', '/visits']
const MANAGER_TABS = ['/dashboard', '/my-day', '/projects', '/reports']
const PRIMARY = ['/dashboard', '/work', '/leads', '/pipeline', '/campaigns', '/projects', '/reports']

/**
 * Where a person can go, decided once.
 *
 * The header, the icon rail and the phone drawer all draw from this, so a
 * destination appears in all three or in none: they can never disagree about
 * who may open a screen. Visibility is exactly the test the API applies —
 * not a second, looser one in the navigation.
 */
export function useNavigation(): Navigation {
  const user = useAuth((s) => s.user)
  const isSuperAdmin = useAuth((s) => s.isSuperAdmin)
  const subscription = useAuth((s) => s.subscription)

  // Overdue count sits next to "Follow-ups" — it is the number that should
  // pull a rep back into the app.
  const { data: counts } = useQuery({
    queryKey: ['follow-up-counts'],
    queryFn: () => apiGet<{ overdue: number; today: number; upcoming: number }>('/follow-ups/counts'),
    // The count is read through the leads route: a role without it is not asked (the server would refuse it).
    enabled: !isSuperAdmin && can.has(user, 'leads.view'),
    refetchInterval: 120_000,
  })

  if (isSuperAdmin) {
    const items: NavItem[] = [
      { to: '/platform', labelKey: 'nav.superAdmin', Icon: ShieldCheck },
      { to: '/readiness', labelKey: 'nav.readiness', Icon: Rocket },
    ]

    return { primary: items, groups: [items], headings: [''], settings: null, all: items, tabs: items }
  }

  /*
   * Each destination needs one permission — the same one the API asks for on the data behind it.
   * A role that cannot open a screen is not offered it, and typing its address sends them home
   * (see RequirePermission); the API refuses the data either way.
   */
  const has = (permission: string) => can.has(user, permission)
  const item = (to: string, labelKey: string, Icon: LucideIcon, permission: string, extra: Partial<NavItem> = {}): NavItem[] =>
    has(permission) && seesPage(user, to) ? [{ to, labelKey, Icon, ...extra }] : []

  const sections: { heading: string; items: NavItem[] }[] = [
    {
      heading: 'nav.section.sales',
      items: [
        ...item('/dashboard', 'nav.dashboard', LayoutDashboard, 'dashboard.view'),
        // Directly under the dashboard: a rep who opens the list first starts by
        // choosing; this screen is the one that tells them.
        ...item('/my-day', 'nav.myDay', ListChecks, 'leads.execute'),
        ...item('/work', 'nav.work', Target, 'leads.execute'),
        ...item('/leads', 'nav.leads', Contact2, 'leads.view'),
        // A client or a broker is not offered the working screens: the server refuses them their data.
        ...(can.external(user) ? [] : item('/inbox', 'nav.inbox', Inbox, 'leads.view')),
        ...item('/pipeline', 'nav.pipeline', Columns3, 'leads.view'),
        // The two steps between interested and sold.
        ...((has('visits.view') || has('reservations.view')) && seesPage(user, '/visits') ? [{ to: '/visits', labelKey: 'nav.visits', Icon: CalendarCheck }] : []),
        // Overdue count sits next to "Follow-ups" — it is the number that should
        // pull a rep back into the app.
        ...item('/tasks', 'nav.tasks', ListChecks, 'leads.execute'),
        // Working a follow-up needs `leads.execute`: finance may read leads and has nothing to work here.
        ...item('/follow-ups', 'nav.followUps', CalendarClock, 'leads.execute', { badge: (counts?.overdue ?? 0) + (counts?.today ?? 0) }),
      ],
    },
    {
      heading: 'nav.section.marketing',
      items: [
        // Where leads come from comes first in this group: every ad account, form, sheet and webhook is a marketing source.
        ...item('/integrations', 'nav.integrations', Plug, 'integrations.view'),
        // Money and ad accounts: the people who may read them.
        ...item('/campaigns', 'nav.campaigns', Megaphone, 'campaigns.view'),
        // A screen the plan does not include is not offered (the server refuses its data either way).
        ...(['tracking_hub', 'advanced_forms', 'attribution'] as const).some((f) => entitled(subscription, f)) ? item('/tracking', 'nav.tracking', Radar, 'tracking.view') : [],
        ...item('/partners', 'nav.partners', HandCoins, 'partners.view'),
        ...item('/agents', 'nav.agents', Bot, 'campaigns.view'),
      ],
    },
    {
      heading: 'nav.section.business',
      items: [
        // The holding's structure; managers and admins only.
        ...item('/companies', 'nav.companies', Network, 'companies.view'),
        ...item('/projects', 'nav.projects', Building2, 'projects.view'),
        // Rules act on everybody's leads, so the same authority as the API.
        ...(entitled(subscription, 'automations') ? item('/automation', 'nav.automation', Workflow, 'automation.view') : []),
        // Its data (the communications centre, the saved messages) is read through the leads route.
        ...(can.external(user) ? [] : item('/emails', 'nav.emails', Mail, 'automation.view')),
        ...item('/reports', 'nav.reports', BarChart3, 'analytics.view'),
        ...item('/audit', 'nav.audit', ScrollText, 'audit.view'),
      ],
    },
    {
      heading: 'nav.administration',
      items: [
        ...item('/users', 'nav.users', Users2, 'users.view'),
        // Building roles and deciding what each sees: the admin's.
        ...item('/access', 'nav.access', ShieldCheck, 'users.edit'),
      ],
    },
  ].filter((section) => section.items.length > 0)

  const groups = sections.map((section) => section.items)
  const headings = sections.map((section) => section.heading)

  const settings: NavItem | null = has('settings.view') ? { to: '/settings', labelKey: 'nav.settings', Icon: Settings } : null
  const all = settings ? [...groups.flat(), settings] : groups.flat()

  const wanted = user?.role === 'sales' || !has('dashboard.view') ? SALES_TABS : MANAGER_TABS
  const chosen = wanted.map((to) => all.find((row) => row.to === to)).filter((row): row is NavItem => Boolean(row))
  // Whatever they cannot open leaves room for the next place they can.
  const tabs = [...chosen, ...all.filter((row) => !chosen.includes(row) && row !== settings)].slice(0, 4)

  return {
    tabs,
    primary: PRIMARY.map((to) => all.find((item) => item.to === to)).filter((item): item is NavItem => Boolean(item)),
    groups,
    headings,
    settings,
    all,
  }
}
