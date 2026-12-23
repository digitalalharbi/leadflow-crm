import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import {
  AlarmClock, AlertTriangle, ArrowUpRight, BellRing, CalendarCheck, CalendarClock, Coins, Flame, Gauge, Inbox, KeyRound, Megaphone,
  PhoneOff, Radar, Rocket, Snowflake, Sparkles, Table2, Target, TrendingUp, UserPlus, Users2, Workflow, Bot, BadgeCheck, BarChart3, Trophy,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Gate } from '@/components/access/Gate'
import { Skeleton } from '@/components/ui'
import { ChartDataTable, LeadFlowChart, FLOW_SERIES, type FlowSeries, platformColor } from '@/components/charts'
import { MiniTrend } from '@/components/charts/MiniTrend'
import {
  ChangePill, DashboardFunnel, Hint, OptionChips, RankedRingBoard, pctChange, type RankedMetric, type RankedRow,
} from '@/components/boards'
import { RingProgress } from '@/components/visual'
import { TeamAutomationView } from '@/components/dashboard/TeamAutomationView'
import { useCommandCenter, type AttentionKey, type CommandCenterData } from '@/features/commandCenter'
import { fetchManager } from '@/features/manager'
import { fetchOps, type Light, type OpsPulseData } from '@/features/ops'
import { formatClock, formatMoneyCompact, formatNumber, initials } from '@/lib/format'
import { cn } from '@/lib/cn'
import { can, useAuth } from '@/stores/auth'
import type { CampaignQualityRow, DashboardData } from '@/types/api'

/**
 * The attention rows that are already a tile above (hot, overdue, first contact late): the board
 * counts each of them once, as a tile, and the queue below carries only what the tiles do not.
 */
const IN_TILES: AttentionKey[] = ['hot', 'overdue_follow_ups', 'sla_breached']

const ICON: Record<AttentionKey, LucideIcon> = {
  priority: Sparkles,
  stalled: Snowflake,
  wrong_fit: Gauge,
  sla_breached: Gauge,
  overdue_follow_ups: CalendarClock,
  hot: Flame,
  appointments_awaiting_outcome: CalendarClock,
  unassigned: Users2,
  automation_failures: Workflow,
  message_failures: Inbox,
}

const URGENCY_DOT: Record<string, string> = {
  critical: 'var(--color-danger)',
  high: 'var(--color-warning)',
  medium: 'var(--brand)',
  low: 'var(--color-border-strong)',
}

const LIGHT: Record<Light, string> = { ok: 'var(--color-success)', watch: 'var(--color-warning)', bad: 'var(--color-danger)' }
const HEALTH: { key: 'automation' | 'tracking' | 'campaigns' | 'backlog'; icon: LucideIcon; to: string }[] = [
  { key: 'automation', icon: Workflow, to: '/automation' },
  { key: 'tracking', icon: Radar, to: '/tracking' },
  { key: 'campaigns', icon: Megaphone, to: '/campaigns' },
  { key: 'backlog', icon: Inbox, to: '/work' },
]

/** The manager endpoint answers 7, 30 or 90 days: the page's period maps to the nearest window that covers it. */
export function managerWindow(days: number): 7 | 30 | 90 {
  return days <= 7 ? 7 : days <= 30 ? 30 : 90
}

/** A cell that fills its row: wrapped rows stretch, so a short last row never leaves a hole. */
const CELL = 'min-w-0 flex-1 basis-[calc(50%-0.375rem)] sm:basis-[calc(33.333%-0.5rem)] lg:basis-[calc(20%-0.6rem)]'

/**
 * The first screen as ONE board.
 *
 * It replaces the strip of period figures, the command centre, today's row and the manager's
 * figures, which counted the same leads in four places. Each figure lives once, as a tile that
 * opens the exact list it counts; the funnel, the response gauge, the work queue and the source
 * ranking read from the same payloads the rest of the product does, so nothing here is arithmetic
 * of its own except a change percentage taken from raw values.
 */
export function HomeBoard({ data, campaigns, days, scoped = false }: {
  data: DashboardData
  /** Null while loading or when this person cannot see reports. */
  campaigns?: CampaignQualityRow[] | null
  /** Length of the page's period, to pick the manager window. */
  days: number
  /** A project or owner is chosen: the manager's figures cover everyone, so they are not mixed into a filtered page. */
  scoped?: boolean
}) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const canReports = can.viewReports(user)
  const [view, setView] = useState<'overview' | 'team'>('overview')

  const { data: command, isLoading: commandLoading } = useCommandCenter()
  const { data: ops } = useQuery({ queryKey: ['ops-pulse'], queryFn: fetchOps, refetchInterval: 60_000, staleTime: 30_000 })
  const window = managerWindow(days)
  const { data: manager } = useQuery({ queryKey: ['manager-center', window], queryFn: () => fetchManager(window), refetchInterval: 120_000, enabled: canReports })
  // The manager endpoint takes a window only (7, 30, 90 days), not a project or an owner. On a filtered page its
  // revenue and SLA would describe a different set of leads than the tiles beside them, so they are left out there.
  const managerFigures = scoped ? null : manager

  const spend = useMemo(() => {
    const costed = (campaigns ?? []).filter((r) => r.spend !== null)

    return costed.length > 0 ? costed.reduce((sum, r) => sum + (r.spend as number), 0) : null
  }, [campaigns])

  return (
    <div className="space-y-3" data-testid="dashboard-board">
      <Header command={command} loading={commandLoading} ops={ops} showViews={Boolean(manager)} view={view} onView={setView} windowHint={t('home.managerWindow', { days: window })} />

      <Tiles data={data} revenue={managerFigures?.kpis.revenue ?? null} windowHint={t('home.managerWindow', { days: window })} />

      {view === 'team' && manager ? (
        <TeamAutomationView data={manager} />
      ) : (
        <>
          <div className="grid gap-3 lg:grid-cols-12">
            <Panel className="lg:col-span-7" title={t('dashboard.funnelTitle')} testId="funnel-card" gate="dashboard.chart.funnel">
              {data.summary.total_leads === 0
                ? <p className="py-6 text-center text-[var(--color-ink-muted)]">—</p>
                : <DashboardFunnel funnel={data.funnel} byPlatform={data.charts.by_platform} spend={spend} />}
            </Panel>
            <Panel className="lg:col-span-5" title={t('dashboard.responseTitle')} hint={managerFigures ? `${t('dashboard.responseHint')} · ${t('home.managerWindow', { days: window })}` : t('dashboard.responseHint')} testId="response-card" gate="dashboard.chart.response_time">
              <ResponseGauge data={data} sla={managerFigures?.sla ?? null} />
            </Panel>
          </div>

          <div className="grid gap-3 lg:grid-cols-12">
            <Panel className="lg:col-span-7" title={t('commandCenter.recommended')} testId="work-queue" to="/work" toLabel={t('dashboard.openQueue')}>
              <WorkQueue command={command} loading={commandLoading} ops={ops} />
            </Panel>
            <Panel className="lg:col-span-5" title={t('home.performance')} testId="home-performance" gate="dashboard.chart.platforms">
              <Sources data={data} campaigns={campaigns ?? null} />
            </Panel>
          </div>

          <FlowAndPeople data={data} command={command} />
        </>
      )}
    </div>
  )
}

/* ---------------------------------------------------------------- shell */

export function Panel({ title, hint, to, toLabel, testId, gate, className, action, children }: {
  title: string
  hint?: string
  /** A control for the panel's corner, beside the link out (a table view toggle, for instance). */
  action?: React.ReactNode
  to?: string
  toLabel?: string
  testId?: string
  gate?: string
  className?: string
  children: React.ReactNode
}) {
  const body = (
    <section className={cn('min-w-0 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-4 shadow-[var(--shadow-card)]', className)} data-testid={testId}>
      <div className="mb-3 flex min-w-0 items-center justify-between gap-2">
        <h2 className="t-card-title flex min-w-0 items-center gap-1" title={title}>
          <span className="truncate">{title}</span>
          {hint && <Hint text={hint} />}
        </h2>
        {(action || to) && (
          <div className="flex shrink-0 items-center gap-1.5" data-print="hide">
            {action}
            {to && (
              <Link to={to} className="chrome-circle !size-9 shrink-0" aria-label={toLabel ?? title}>
                <ArrowUpRight className="size-4 rtl:-scale-x-100" aria-hidden />
              </Link>
            )}
          </div>
        )}
      </div>
      {children}
    </section>
  )

  return gate ? <Gate element={gate}>{body}</Gate> : body
}

/* --------------------------------------------------------------- header */

/**
 * What is waiting on a person, in one number and one way in; the four lights of the machinery;
 * and, for someone who reads reports, the switch between today's board and the team's.
 */
function Header({ command, loading, ops, showViews, view, onView, windowHint }: {
  command?: CommandCenterData
  loading: boolean
  ops?: OpsPulseData
  showViews: boolean
  view: 'overview' | 'team'
  onView: (next: 'overview' | 'team') => void
  /** The window the team view covers, as a tooltip. */
  windowHint: string
}) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const total = command ? command.attention_leads ?? command.attention.length : null
  const critical = Boolean(command?.attention.some((row) => row.severity === 'critical'))

  return (
    <section className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2" data-testid="command-center">
      <div className="flex min-w-0 items-center gap-3">
        {loading || total === null ? <Skeleton className="h-11 w-44 rounded-full" /> : (
          <>
            <span className={cn('grid size-11 shrink-0 place-items-center rounded-full', critical ? 'bg-[color-mix(in_srgb,var(--color-danger)_14%,transparent)] text-[var(--color-danger)]' : 'bg-[var(--brand-soft)] text-[var(--brand-text)]')} aria-hidden>
              <BellRing className="size-5" />
            </span>
            <span className="min-w-0">
              <span className={cn('block text-[1.75rem] font-bold leading-none tabular-nums', critical && 'text-[var(--color-danger)]')} data-testid="attention-total" dir="ltr" style={{ textAlign: 'start' }}>{formatNumber(total, i18n.language)}</span>
              <span className="t-caption block truncate">{total > 0 ? t('home.attentionTotal') : t('home.clear')}</span>
            </span>
          </>
        )}
        {command && command.open_leads > 0 && (
          <Link to="/work" data-testid="start-work"
            className="pressable inline-flex min-h-11 shrink-0 items-center gap-2 rounded-full bg-[var(--brand)] px-4 text-[0.9375rem] font-semibold text-[var(--brand-contrast)] hover:brightness-110">
            <Rocket className="size-4" aria-hidden />
            {t('home.startWork')}
          </Link>
        )}
      </div>

      <div className="ms-auto flex min-w-0 flex-wrap items-center gap-2">
        {ops?.health && (
          <ul className="flex flex-wrap gap-1.5" data-testid="ops-health">
            {HEALTH.map(({ key, icon: Icon, to }) => {
              const h = ops.health![key]
              // A light for a screen this person may not open is a light, not a link to a redirect.
              const open = key !== 'automation' || can.has(user, 'automation.view')
              const label = `${t(`ops.health.${key}`)} · ${h.state === 'ok' ? t('ops.ok') : formatNumber(h.count, i18n.language)}`
              const pill = 'inline-flex max-w-44 items-center gap-1.5 rounded-full bg-[var(--color-surface)] py-1 pe-3 ps-1 shadow-[var(--shadow-card)]'
              const inner = (
                <>
                  <span className="grid size-6 shrink-0 place-items-center rounded-full text-white" style={{ background: LIGHT[h.state] }} aria-hidden><Icon className="size-3.5" /></span>
                  <span className="truncate text-[0.875rem] font-semibold">{label}</span>
                </>
              )

              return (
                <li key={key} className="min-w-0">
                  {open
                    ? <Link to={to} title={label} data-testid={`health-${key}`} data-state={h.state} className={cn('pressable', pill)}>{inner}</Link>
                    : <span title={label} data-testid={`health-${key}`} data-state={h.state} className={pill}>{inner}</span>}
                </li>
              )
            })}
          </ul>
        )}
        {showViews && (
          <span className="inline-flex items-center gap-1">
          <OptionChips
            label={t('home.views.label')}
            testId="home-view"
            value={view}
            onChange={(next) => onView(next as 'overview' | 'team')}
            options={[{ key: 'overview', label: t('home.views.overview') }, { key: 'team', label: t('home.views.team') }]}
          />
          <Hint text={windowHint} />
          </span>
        )}
      </div>
    </section>
  )
}

/* ---------------------------------------------------------------- tiles */

interface Tile {
  key: string
  label: string
  icon: LucideIcon
  /** Absent (null) shows a dash. */
  value: number | null
  shown?: string
  to: string
  testId: string
  change?: number | null
  urgent?: boolean
  spark?: number[]
  gate?: string
  revenue?: boolean
  /** A tooltip for a figure whose period differs from the page's. */
  hint?: string
}

/**
 * Every figure once. The first group is the period against the one before it; the second is what
 * is waiting today. All counts are the dashboard payload's own (LeadCounters rules), and each tile
 * opens the list it counts.
 */
function Tiles({ data, revenue, windowHint }: { data: DashboardData; revenue: number | null; windowHint?: string }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const c = data.comparison
  const s = data.summary
  const series = (key: 'leads' | 'qualified' | 'won') => (data.timeline ?? []).map((point) => point[key])
  const rate = s.conversion_rate
  const previousRate = c && c.total > 0 ? (c.won / c.total) * 100 : null

  const tiles: Tile[] = [
    { key: 'total', label: t('dashboard.totalLeads'), icon: Users2, value: s.total_leads, to: '/leads', testId: 'kpi-total', change: pctChange(s.total_leads, c?.total), spark: series('leads') },
    { key: 'new', label: t('dashboard.newToday'), icon: UserPlus, value: data.today.new_leads, to: '/leads?view=new_today', testId: 'kpi-new', gate: 'dashboard.kpi.leads_today' },
    { key: 'hot', label: t('dashboard.hotLeads'), icon: Flame, value: s.hot_leads, to: '/leads?view=hot', testId: 'kpi-hot', change: pctChange(s.hot_leads, c?.hot) },
    { key: 'qualified', label: t('dashboard.qualified'), icon: BadgeCheck, value: s.qualified, to: '/leads?status[]=qualified', testId: 'kpi-qualified', change: pctChange(s.qualified, c?.qualified), spark: series('qualified'), gate: 'dashboard.kpi.qualified' },
    { key: 'appointments', label: t('dashboard.appointments'), icon: CalendarCheck, value: s.appointments, to: '/leads?status[]=appointment', testId: 'kpi-appointments', change: pctChange(s.appointments, c?.appointments) },
    { key: 'won', label: t('dashboard.won'), icon: Trophy, value: s.won, to: '/leads?status[]=won', testId: 'kpi-won', change: pctChange(s.won, c?.won), spark: series('won') },
    {
      key: 'conversion', label: t('home.conversion'), icon: TrendingUp, value: rate, shown: rate === null ? '—' : `${rate.toFixed(1)}%`,
      to: '/reports', testId: 'kpi-conversion', change: pctChange(rate, previousRate), gate: 'dashboard.kpi.conversion',
    },
    { key: 'due', label: t('dashboard.followUpsToday'), icon: AlarmClock, value: data.today.follow_ups_today, to: '/follow-ups?bucket=today', testId: 'kpi-due' },
    { key: 'overdue', label: t('dashboard.followUpsOverdue'), icon: AlertTriangle, value: data.today.follow_ups_overdue, to: '/follow-ups?bucket=overdue', testId: 'kpi-overdue', urgent: data.today.follow_ups_overdue > 0, gate: 'dashboard.kpi.overdue' },
    { key: 'awaiting', label: t('dashboard.awaitingContact'), icon: PhoneOff, value: data.today.awaiting_first_contact, to: '/leads?awaiting_contact=1', testId: 'kpi-awaiting', urgent: data.today.awaiting_first_contact > 0 },
  ]

  if (revenue !== null && can.has(user, 'revenue.view')) {
    tiles.push({ key: 'revenue', label: t('manager.kpi.revenue'), icon: Coins, value: revenue, shown: formatMoneyCompact(revenue, 'SAR', i18n.language), to: '/reports', testId: 'kpi-revenue', gate: 'dashboard.kpi.revenue', revenue: true, hint: windowHint })
  }

  return (
    <div className="flex flex-wrap gap-3" data-testid="kpi-row">
      {tiles.map((tile) => {
        const Icon = tile.icon
        const card = (
          <Link
            key={tile.key}
            to={tile.to}
            data-testid={tile.testId}
            title={tile.hint}
            className={cn(
              'pressable flex h-full min-w-0 flex-col justify-between gap-1.5 rounded-[var(--radius-card)] border p-3 shadow-[var(--shadow-card)] transition-shadow hover:shadow-[var(--shadow-raised)]',
              tile.urgent ? 'border-[color-mix(in_srgb,var(--color-danger)_35%,var(--color-line))] bg-[color-mix(in_srgb,var(--color-danger)_7%,var(--color-surface))]' : 'border-[var(--color-line)] bg-[var(--color-surface)]',
              tile.revenue && 'border-t-[3px] border-t-[var(--accent)]',
            )}
          >
            <span className="flex min-w-0 items-center gap-2">
              <span className={cn('grid size-7 shrink-0 place-items-center rounded-full', tile.urgent ? 'bg-[color-mix(in_srgb,var(--color-danger)_14%,transparent)] text-[var(--color-danger)]' : 'bg-[var(--brand-soft)] text-[var(--brand-text)]')} aria-hidden>
                <Icon className="size-4" />
              </span>
              <span className="min-w-0 truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={tile.label}>{tile.label}</span>
            </span>
            <span className="flex min-w-0 items-end justify-between gap-2">
              <span
                className={cn('block min-w-0 truncate text-[1.625rem] font-bold leading-tight tabular-nums', tile.urgent && 'text-[var(--color-danger)]')}
                data-testid={`${tile.testId}-value`}
                dir="ltr"
                style={{ textAlign: 'start' }}
              >
                {tile.shown ?? (tile.value === null ? '—' : formatNumber(tile.value, i18n.language))}
              </span>
              {tile.spark && tile.spark.length > 1 && <span className="hidden shrink-0 sm:block"><MiniTrend values={tile.spark} color="var(--brand)" /></span>}
            </span>
            <span className="min-h-6">{tile.change !== undefined && <ChangePill change={tile.change} />}</span>
          </Link>
        )

        return (
          <div key={tile.key} className={CELL}>
            {tile.gate ? <Gate element={tile.gate}>{card}</Gate> : card}
          </div>
        )
      })}
    </div>
  )
}

/* ---------------------------------------------------------- response gauge */

const BUCKET_COLOR: Record<string, string> = {
  under_5: 'var(--color-success)',
  under_15: 'var(--brand)',
  under_30: 'var(--color-warning)',
  over_30: 'var(--color-danger)',
}

/**
 * How fast people were reached: a gauge for the share reached inside the promise, the four speed
 * bands as one proportional bar, the median, and the leads nobody has reached yet as a link.
 */
function ResponseGauge({ data, sla }: { data: DashboardData; sla: NonNullable<Awaited<ReturnType<typeof fetchManager>>>['sla'] | null }) {
  const { t, i18n } = useTranslation()
  const r = data.response_time
  const within = r.buckets.filter((b) => b.key !== 'over_30').reduce((sum, b) => sum + b.count, 0)
  // The workspace's own promise when the manager's figure is there; the 30-minute band otherwise.
  const percent = sla ? sla.compliance.percent : r.contacted > 0 ? Math.round((within / r.contacted) * 100) : null
  const tone = percent === null ? 'neutral' : percent >= 80 ? 'good' : percent >= 50 ? 'warn' : 'bad'
  const median = r.median_seconds === null ? '—' : humanDuration(r.median_seconds, t)

  if (r.contacted === 0 && r.uncontacted === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="response-empty">—</p>

  return (
    <div className="space-y-3">
      <div className="flex items-center gap-4">
        <RingProgress value={percent ?? 0} size={104} thickness={11} tone={tone} label={t('manager.sla.ring')} testId="sla-ring">
          <span className="text-[1.375rem] font-extrabold tabular-nums" data-testid="sla-percent" dir="ltr">{percent === null ? '—' : `${formatNumber(percent, i18n.language)}%`}</span>
        </RingProgress>
        <dl className="grid min-w-0 flex-1 grid-cols-2 gap-2 text-center">
          <div className="min-w-0 rounded-xl bg-[var(--color-chrome-fill)] px-2 py-1.5">
            <dt className="t-caption truncate">{t('response.median')}</dt>
            <dd className="truncate text-[1.0625rem] font-bold tabular-nums" dir="ltr" data-testid="response-median">{median}</dd>
          </div>
          <Link to="/leads?awaiting_contact=1" data-testid="sla-breached" className="pressable min-w-0 rounded-xl bg-[color-mix(in_srgb,var(--color-danger)_9%,transparent)] px-2 py-1.5">
            <dt className="t-caption truncate">{t('dashboard.awaitingContact')}</dt>
            <dd className="truncate text-[1.0625rem] font-bold tabular-nums text-[var(--color-danger)]" dir="ltr">{formatNumber(sla ? sla.breached_first_contact : r.uncontacted, i18n.language)}</dd>
          </Link>
        </dl>
      </div>

      {r.contacted > 0 && (
        <div>
          <div className="flex h-3 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" role="img" aria-label={t('dashboard.responseTitle')} data-testid="response-bands">
            {r.buckets.filter((b) => b.count > 0).map((b) => (
              <span key={b.key} title={`${t(`response.${b.key}`)} · ${formatNumber(b.count, i18n.language)}`} style={{ width: `${(b.count / r.contacted) * 100}%`, background: BUCKET_COLOR[b.key] }} />
            ))}
          </div>
          <ul className="mt-1.5 flex flex-wrap gap-x-3 gap-y-1">
            {r.buckets.map((b) => (
              <li key={b.key} className="inline-flex min-w-0 items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]">
                <span aria-hidden className="size-2 shrink-0 rounded-full" style={{ background: BUCKET_COLOR[b.key] }} />
                <span className="truncate">{t(`response.${b.key}`)}</span>
                <span className="font-semibold tabular-nums text-[var(--color-ink)]" dir="ltr">{formatNumber(b.count, i18n.language)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  )
}

function humanDuration(seconds: number, t: (key: string) => string): string {
  if (seconds < 90) return `${Math.round(seconds)} ${t('units.seconds')}`
  if (seconds < 5400) return `${Math.round(seconds / 60)} ${t('units.minutes')}`
  if (seconds < 172_800) return `${Math.round(seconds / 3600)} ${t('units.hours')}`

  return `${Math.round(seconds / 86_400)} ${t('units.days')}`
}

/* ------------------------------------------------------------ work queue */

/**
 * Today's work as cards: what is waiting (one card per list with anything in it), then the leads
 * to start with, ranked exactly as «اعمل الآن» ranks them.
 */
function WorkQueue({ command, loading, ops }: { command?: CommandCenterData; loading: boolean; ops?: OpsPulseData }) {
  const { t, i18n } = useTranslation()

  if (loading || !command) return <Skeleton className="h-40" />

  const waiting: Array<{ key: string; label: string; count: number; to: string; icon: LucideIcon; critical: boolean; testId: string }> = command.attention
    .filter((row) => !IN_TILES.includes(row.key))
    .map((row) => ({
      key: row.key,
      label: t(`commandCenter.attention.${row.key}`, { minutes: row.minutes }),
      count: row.count,
      to: row.href,
      icon: ICON[row.key] ?? Gauge,
      critical: row.severity === 'critical',
      testId: `attention-${row.key}`,
    }))

  const extra: Array<[keyof OpsPulseData['answers'], string, LucideIcon, boolean]> = [
    ['needs_human', '/leads?view=needs_human', Bot, true],
    ['visits_today', '/visits', CalendarCheck, false],
    ['reservations_pending', '/visits', KeyRound, false],
  ]
  for (const [key, to, icon, critical] of extra) {
    const count = ops?.answers[key]
    if (typeof count === 'number' && count > 0) waiting.push({ key, label: t(`ops.answer.${key}`), count, to, icon, critical, testId: `ops-${key}` })
  }

  return (
    <div className="space-y-3">
      {waiting.length > 0 && (
        <ul className="flex flex-wrap gap-2" data-testid="attention-list">
          {waiting.map(({ key, label, count, to, icon: Icon, critical, testId }) => (
            <li key={key} className="min-w-0 flex-1 basis-[calc(50%-0.25rem)] sm:basis-[calc(33.333%-0.4rem)]">
              <Link to={to} data-testid={testId} title={label}
                className={cn('pressable flex h-full min-w-0 items-center gap-2 rounded-xl px-2.5 py-2', critical ? 'bg-[color-mix(in_srgb,var(--color-danger)_9%,transparent)]' : 'bg-[color-mix(in_srgb,var(--color-warning)_11%,transparent)]')}>
                <Icon className="size-4 shrink-0" style={{ color: critical ? 'var(--color-danger)' : 'var(--color-warning)' }} aria-hidden />
                <span className="min-w-0 flex-1 truncate text-[0.875rem]">{label}</span>
                <span className="text-[1.0625rem] font-bold tabular-nums" dir="ltr">{formatNumber(count, i18n.language)}</span>
              </Link>
            </li>
          ))}
        </ul>
      )}

      {command.recommended.length === 0 ? (
        <p className="flex items-center gap-2 py-3 text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="no-recommendations">
          <Target className="size-4" aria-hidden />
          {t('commandCenter.nothingToDo')}
        </p>
      ) : (
        <ul className="flex flex-wrap gap-2" data-testid="recommended-list">
          {command.recommended.map((item) => (
            <li key={item.id} className="min-w-0 flex-1 basis-full sm:basis-[calc(50%-0.25rem)]">
              <Link to={`/leads/${item.id}`} data-testid="recommended-item"
                className="pressable flex h-full min-w-0 items-center gap-2.5 rounded-xl border border-[var(--color-line)] p-2.5 hover:bg-[var(--color-surface-muted)]">
                <span className="relative grid size-9 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[0.8125rem] font-semibold text-[var(--brand-text)]" aria-hidden>
                  {initials(item.name)}
                  <span className="absolute -bottom-0.5 -end-0.5 size-3 rounded-full border-2 border-[var(--color-surface)]" style={{ background: URGENCY_DOT[item.urgency] }} />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-[0.9375rem] font-medium" title={item.name}>{item.name}</span>
                  <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={item.reason}>{item.reason}</span>
                </span>
                <span className="max-w-24 shrink-0 truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem]">{t(`work.action.${item.action}`)}</span>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

/* ---------------------------------------------------------------- sources */


/**
 * Where the leads come from, as the shared ring-and-ranked-list: platforms, or (for someone who
 * reads reports) campaigns. Spend and cost per lead appear only where somebody entered a cost.
 */
function Sources({ data, campaigns }: { data: DashboardData; campaigns: CampaignQualityRow[] | null }) {
  const { t, i18n } = useTranslation()
  const [by, setBy] = useState<'platform' | 'campaign'>('platform')
  const num = (v: number) => formatNumber(v, i18n.language)
  const money = (v: number) => formatMoneyCompact(v, 'SAR', i18n.language)
  const hasCampaigns = (campaigns?.length ?? 0) > 0
  const mode = by === 'campaign' && hasCampaigns ? 'campaign' : 'platform'

  const rows = useMemo<RankedRow[]>(() => {
    const platformHref = (key: string) => `/leads?platform[]=${encodeURIComponent(key)}`

    if (mode === 'campaign') {
      return (campaigns ?? []).filter((r) => r.leads > 0).map((r) => ({
        key: `${r.platform}:${r.campaign}`, label: r.campaign, color: platformColor(r.platform), href: platformHref(r.platform),
        values: { leads: r.leads, qualified: r.qualified, won: r.won, spend: r.spend, cpl: r.cost_per_lead },
      }))
    }

    if (!hasCampaigns) {
      return data.charts.by_platform.filter((p) => p.count > 0).map((p) => ({
        key: p.key, label: t(`platforms.${p.key}`, { defaultValue: p.key }), color: platformColor(p.key), href: platformHref(p.key), values: { leads: p.count },
      }))
    }

    const byPlatform = new Map<string, { leads: number; qualified: number; won: number; spend: number | null }>()
    for (const r of campaigns ?? []) {
      const row = byPlatform.get(r.platform) ?? { leads: 0, qualified: 0, won: 0, spend: null }
      row.leads += r.leads
      row.qualified += r.qualified
      row.won += r.won
      if (r.spend !== null) row.spend = (row.spend ?? 0) + r.spend
      byPlatform.set(r.platform, row)
    }

    return [...byPlatform.entries()].filter(([, v]) => v.leads > 0).map(([key, v]) => ({
      key, label: t(`platforms.${key}`, { defaultValue: key }), color: platformColor(key), href: platformHref(key),
      values: { leads: v.leads, qualified: v.qualified, won: v.won, spend: v.spend, cpl: v.spend !== null && v.leads > 0 ? v.spend / v.leads : null },
    }))
  }, [mode, campaigns, hasCampaigns, data.charts.by_platform, t])

  const metrics = useMemo<RankedMetric[]>(() => {
    const list: RankedMetric[] = [{ key: 'leads', label: t('dashboard.totalLeads'), format: num }]
    if (hasCampaigns) {
      list.push({ key: 'qualified', label: t('dashboard.qualified'), format: num }, { key: 'won', label: t('dashboard.won'), format: num })
      if (rows.some((r) => r.values.spend != null)) list.push({ key: 'spend', label: t('campaigns.spend'), format: money }, { key: 'cpl', label: t('campaignQuality.costPerLead'), format: money, additive: false })
    }

    return list
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [hasCampaigns, rows, i18n.language, t])

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="sources-empty">—</p>

  return (
    <div className="space-y-2">
      {hasCampaigns && (
        <OptionChips label={t('home.performance')} testId="performance" value={mode}
          onChange={(next) => setBy(next as 'platform' | 'campaign')}
          options={[{ key: 'platform', label: t('home.sources') }, { key: 'campaign', label: t('home.campaigns') }]} />
      )}
      <RankedRingBoard key={mode} rows={rows} metrics={metrics} initialMetric="leads" limit={5} testId="sources-board" />
    </div>
  )
}

/* ------------------------------------------------------ flow and people */

function FlowAndPeople({ data, command }: { data: DashboardData; command?: CommandCenterData }) {
  const { t } = useTranslation()
  const [series, setSeries] = useState<FlowSeries>('leads')
  const [showTable, setShowTable] = useState(false)
  const appointments = command?.appointments_today ?? []
  const workload = command?.workload ?? []
  const hasPeople = appointments.length > 0 || workload.length > 0
  const empty = (data.timeline ?? []).every((p) => p.leads + p.qualified + p.won === 0)

  return (
    <div className="grid gap-3 lg:grid-cols-12">
      <Panel
        className={hasPeople ? 'lg:col-span-8' : 'lg:col-span-12'} title={t('charts.leadFlow.title')} testId="lead-flow"
        action={!empty && (
          // Colour never carries the series alone: every figure behind the bars is one press away.
          <button type="button" onClick={() => setShowTable((previous) => !previous)} aria-pressed={showTable}
            aria-label={t(showTable ? 'charts.showChart' : 'charts.showTable')} title={t(showTable ? 'charts.showChart' : 'charts.showTable')}
            data-testid="lead-flow-table-toggle" className="chrome-circle !size-9">
            {showTable ? <BarChart3 className="size-4" aria-hidden /> : <Table2 className="size-4" aria-hidden />}
          </button>
        )}
      >
        {!showTable && (
          <OptionChips label={t('charts.leadFlow.title')} testId="series" value={series} onChange={(k) => setSeries(k as FlowSeries)}
            options={FLOW_SERIES.map((key) => ({ key, label: t(`charts.leadFlow.${key}`) }))} className="mb-2" />
        )}
        {empty ? <p className="py-10 text-center text-[var(--color-ink-muted)]">—</p> : showTable ? (
          <ChartDataTable height={210} table={{
            head: [t('charts.leadFlow.day'), t('charts.leadFlow.leads'), t('charts.leadFlow.qualified'), t('charts.leadFlow.won')],
            rows: (data.timeline ?? []).map((point) => [point.date, point.leads, point.qualified, point.won]),
          }} />
        ) : <LeadFlowChart points={data.timeline ?? []} series={series} height={210} />}
      </Panel>

      {hasPeople && (
        <Panel className="lg:col-span-4" title={t('commandCenter.workload')} testId="team-and-appointments">
          <div className="space-y-3">
            {workload.length > 0 && (
              <div data-testid="team-workload" className="flex flex-wrap gap-2">
                {workload.slice(0, 6).map((member) => (
                  <span key={member.id} title={`${member.name} · ${member.open}`} className="inline-flex min-w-0 max-w-full items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] py-0.5 pe-2.5 ps-0.5">
                    <span className="grid size-7 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[0.75rem] font-semibold text-[var(--brand-text)]">{initials(member.name)}</span>
                    <span className="truncate text-[0.8125rem] tabular-nums" dir="ltr">{member.open}</span>
                    {member.overdue > 0 && <span className="text-[0.8125rem] font-bold tabular-nums text-[var(--color-danger)]" dir="ltr">{member.overdue}</span>}
                  </span>
                ))}
              </div>
            )}
            {appointments.length > 0 && (
              <ul className="space-y-1" data-testid="appointments-today">
                {appointments.slice(0, 4).map((a) => (
                  <li key={a.id}>
                    <Link to={a.lead_id ? `/leads/${a.lead_id}` : '/visits'} className="pressable flex min-w-0 items-center gap-2 rounded-lg bg-[var(--brand-soft)] px-2.5 py-1.5">
                      <CalendarClock className="size-4 shrink-0 text-[var(--brand-text)]" aria-hidden />
                      <span className="w-12 shrink-0 text-[0.875rem] font-semibold tabular-nums" dir="ltr">{formatClock(a.at)}</span>
                      <span className="min-w-0 flex-1 truncate text-[0.9375rem]" title={a.lead ?? ''}>{a.lead ?? '—'}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </Panel>
      )}
    </div>
  )
}
