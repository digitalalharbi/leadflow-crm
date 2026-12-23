import { useState } from 'react'
import { Link } from 'react-router-dom'
import {
  ArrowUpRight, CalendarClock, ChevronLeft, ChevronRight, Gauge, Rocket, Snowflake, Sparkles, Users2,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ChartCard, LeadFlowChart, type FlowSeries, FLOW_SERIES, platformColor } from '@/components/charts'
import { Skeleton } from '@/components/ui'
import { useCommandCenter, type AttentionKey, type CommandCenterData } from '@/features/commandCenter'
import { formatClock, formatMoneyCompact, formatNumber, initials } from '@/lib/format'
import { cn } from '@/lib/cn'
import type { CampaignQualityRow, DashboardData } from '@/types/api'

const ICON: Record<AttentionKey, LucideIcon> = {
  priority: Sparkles,
  stalled: Snowflake,
  wrong_fit: Gauge,
  sla_breached: Gauge,
  overdue_follow_ups: CalendarClock,
  hot: Sparkles,
  appointments_awaiting_outcome: CalendarClock,
  unassigned: Users2,
  automation_failures: Gauge,
  message_failures: Gauge,
}

const URGENCY_DOT: Record<string, string> = {
  critical: 'var(--color-danger)',
  high: 'var(--color-warning)',
  medium: 'var(--brand)',
  low: 'var(--color-border-strong)',
}

/**
 * The first screen, in the order a person asks the questions.
 *
 * 1. What is waiting for me (one press each).
 * 2. How am I doing against the last period (six figures with their change).
 * 3. Where do the leads come from and which campaign earns its keep.
 * 4. Who do I start with, and how the days have gone.
 *
 * Every figure is a link to the list it counts, and every number is one the
 * product already had: this is a re-arrangement, not new arithmetic.
 */
export function DashboardBoard({
  data,
  campaigns,
}: {
  data: DashboardData
  /** Null while loading or when this person cannot see reports. */
  campaigns?: CampaignQualityRow[] | null
}) {
  const { t } = useTranslation()
  const { data: command, isLoading } = useCommandCenter()
  const [series, setSeries] = useState<FlowSeries>('leads')

  return (
    <div className="space-y-3" data-testid="dashboard-board">
      <div className="grid gap-3 lg:grid-cols-12">
        <div className="lg:col-span-5">
          {isLoading || !command ? <Skeleton className="h-60 rounded-[var(--radius-card)]" /> : <AttentionCard command={command} />}
        </div>
        <div className="lg:col-span-7">
          <KpiRow data={data} />
        </div>
      </div>

      <div className="grid gap-3 lg:grid-cols-12">
        <div className={cn(hasPerformance(data, campaigns) ? 'lg:col-span-5' : 'hidden')}>
          <PerformanceCard data={data} campaigns={campaigns} />
        </div>
        <div className={hasPerformance(data, campaigns) ? 'lg:col-span-7' : 'lg:col-span-12'}>
          <ChartCard
            className="h-full"
            title={t('charts.leadFlow.title')}
            icon
            height={230}
            testId="lead-flow"
            empty={(data.timeline ?? []).every((p) => p.leads + p.qualified + p.won === 0)}
            emptyMessage={t('dashboard.noData')}
            action={<SeriesToggle value={series} onChange={setSeries} />}
            table={{
              head: [
                t('charts.leadFlow.day'),
                t('charts.leadFlow.leads'),
                t('charts.leadFlow.qualified'),
                t('charts.leadFlow.won'),
              ],
              rows: (data.timeline ?? []).map((point) => [point.date, point.leads, point.qualified, point.won]),
            }}
          >
            <LeadFlowChart points={data.timeline ?? []} series={series} height={230} />
          </ChartCard>
        </div>
      </div>

      <RecommendedTable command={command} loading={isLoading} />

      {command && (command.workload.length > 0 || command.appointments_today.length > 0) && (
        <TeamAndAppointments command={command} />
      )}
    </div>
  )
}

/* ------------------------------------------------------------- attention */

/**
 * What is waiting on a person, first on the page.
 *
 * One number (distinct leads, so a lead that is hot and overdue counts once),
 * one big button into the work queue, and a tappable row per list that has
 * anything in it. Rows with nothing in them are not drawn; when nothing is
 * waiting the card says so in one line.
 */
function AttentionCard({ command }: { command: CommandCenterData }) {
  const { t, i18n } = useTranslation()
  const total = command.attention_leads ?? command.attention.length
  const critical = command.attention.some((row) => row.severity === 'critical')
  const Arrow = i18n.dir() === 'rtl' ? ChevronLeft : ChevronRight

  return (
    <section
      className={cn(
        'flex h-full flex-col gap-3 rounded-[var(--radius-card)] border bg-[var(--color-surface)] p-4 shadow-[var(--shadow-card)]',
        critical ? 'border-[color-mix(in_srgb,var(--color-danger)_40%,var(--color-line))]' : 'border-[var(--color-line)]',
      )}
      data-testid="command-center"
    >
      <div className="flex items-center justify-between gap-3">
        <div className="min-w-0">
          <h2 className="t-card-title">{critical ? t('commandCenter.needsYou') : t('commandCenter.title')}</h2>
          <p className="mt-0.5 flex items-baseline gap-1.5 text-[0.875rem] text-[var(--color-ink-muted)]">
            <span
              className={cn('text-[1.75rem] font-bold leading-none tabular-nums', critical ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink)]')}
              data-testid="attention-total"
            >
              {formatNumber(total)}
            </span>
            {total > 0 ? t('home.attentionTotal') : t('home.clear')}
          </p>
        </div>
        {command.open_leads > 0 && (
          <Link
            to="/work"
            data-testid="start-work"
            className="pressable inline-flex min-h-11 shrink-0 items-center gap-2 rounded-full bg-[var(--brand)] px-4 text-[0.9375rem] font-semibold text-[var(--brand-contrast)] hover:brightness-110"
          >
            <Rocket className="size-4" aria-hidden />
            {t('home.startWork')}
          </Link>
        )}
      </div>

      {command.attention.length > 0 && (
        <ul className="-mx-1 divide-y divide-[var(--color-line)]" data-testid="attention-list">
          {command.attention.map((row) => {
            // A key the server adds before this screen learns it must not blank the dashboard.
            const Icon = ICON[row.key] ?? Gauge
            return (
              <li key={row.key}>
                <Link
                  to={row.href}
                  data-testid={`attention-${row.key}`}
                  className="pressable flex min-h-11 items-center gap-2.5 rounded-lg px-2 py-2 hover:bg-[var(--color-surface-muted)]"
                >
                  <span
                    className="grid size-8 shrink-0 place-items-center rounded-full"
                    style={{ background: `color-mix(in srgb, ${row.severity === 'critical' ? 'var(--color-danger)' : 'var(--color-warning)'} 14%, transparent)` }}
                  >
                    <Icon className="size-4" style={{ color: row.severity === 'critical' ? 'var(--color-danger)' : 'var(--color-warning)' }} aria-hidden />
                  </span>
                  <span className="min-w-0 flex-1 truncate text-[0.9375rem]">
                    {t(`commandCenter.attention.${row.key}`, { minutes: row.minutes })}
                  </span>
                  <span className="text-[1rem] font-bold tabular-nums">{formatNumber(row.count)}</span>
                  <Arrow className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
                </Link>
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}

/* ------------------------------------------------------------------- KPIs */

/**
 * Six figures, each with its change against the previous period. The change
 * is shown only when the period has a previous one to compare with, so an
 * "all time" view has no invented deltas.
 */
function KpiRow({ data }: { data: DashboardData }) {
  const { t } = useTranslation()
  const c = data.comparison
  const s = data.summary
  const rate = s.conversion_rate
  const previousRate = c && c.total > 0 ? (c.won / c.total) * 100 : null

  const tiles: Array<{
    key: string
    label: string
    value: number
    shown?: string
    previous?: number | null
    to: string
    testId: string
  }> = [
    { key: 'total', label: t('dashboard.totalLeads'), value: s.total_leads, previous: c?.total, to: '/leads', testId: 'kpi-total' },
    { key: 'hot', label: t('dashboard.hotLeads'), value: s.hot_leads, previous: c?.hot, to: '/leads?view=hot', testId: 'kpi-hot' },
    { key: 'qualified', label: t('dashboard.qualified'), value: s.qualified, previous: c?.qualified, to: '/leads?status[]=qualified', testId: 'kpi-qualified' },
    { key: 'appointments', label: t('dashboard.appointments'), value: s.appointments, previous: c?.appointments, to: '/leads?status[]=appointment', testId: 'kpi-appointments' },
    { key: 'won', label: t('dashboard.won'), value: s.won, previous: c?.won, to: '/leads?status[]=won', testId: 'kpi-won' },
    {
      key: 'conversion',
      label: t('home.conversion'),
      value: rate ?? 0,
      // No leads, no rate: a dash, never 0.0%.
      shown: rate === null ? '—' : `${rate.toFixed(1)}%`,
      previous: rate === null ? null : previousRate,
      to: '/reports',
      testId: 'kpi-conversion',
    },
  ]

  return (
    <div className="grid h-full grid-cols-2 gap-3 sm:grid-cols-3" data-testid="kpi-row">
      {tiles.map((tile) => (
        <div
          key={tile.key}
          className="flex flex-col justify-between gap-1.5 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3.5 shadow-[var(--shadow-card)]"
        >
          <Link to={tile.to} data-testid={tile.testId} className="pressable min-w-0">
            <span className="block truncate text-[0.875rem] text-[var(--color-ink-muted)]">{tile.label}</span>
            <span
              className="mt-0.5 block text-[1.75rem] font-bold leading-tight tabular-nums"
              data-testid={`${tile.testId}-value`}
              dir="ltr"
              style={{ textAlign: 'start' }}
            >
              {tile.shown ?? formatNumber(tile.value)}
            </span>
          </Link>
          <span className="min-h-6">
            <DeltaPill value={tile.value} previous={tile.previous} />
          </span>
        </div>
      ))}
    </div>
  )
}

/* ------------------------------------------------------------ performance */

function hasPerformance(data: DashboardData, campaigns?: CampaignQualityRow[] | null) {
  return data.charts.by_platform.some((p) => p.count > 0) || (campaigns?.length ?? 0) > 0
}

/**
 * Where the leads come from, and which campaign is worth keeping.
 *
 * One card, two views the person switches between with chips: sources
 * (platforms, from the dashboard's own figures) and campaigns (the campaign
 * quality report, only for someone who may read reports). A bar is the share
 * of the biggest row; the line under it says how many of them qualified.
 */
function PerformanceCard({ data, campaigns }: { data: DashboardData; campaigns?: CampaignQualityRow[] | null }) {
  const { t, i18n } = useTranslation()
  const sourceRows = data.charts.by_platform.filter((p) => p.count > 0).toSorted((a, b) => b.count - a.count).slice(0, 5)
  const campaignRows = (campaigns ?? []).filter((r) => r.leads > 0).toSorted((a, b) => b.leads - a.leads).slice(0, 5)
  const canCampaigns = campaignRows.length > 0
  const [tab, setTab] = useState<'sources' | 'campaigns'>('sources')
  const view = tab === 'campaigns' && canCampaigns ? 'campaigns' : sourceRows.length > 0 ? 'sources' : 'campaigns'

  const rows = view === 'sources'
    ? sourceRows.map((p) => ({
      key: p.key,
      name: t(`platforms.${p.key}`, { defaultValue: p.key }),
      platform: p.key,
      leads: p.count,
      note: null as string | null,
      to: `/leads?platform[]=${encodeURIComponent(p.key)}`,
    }))
    : campaignRows.map((r) => ({
      key: `${r.platform}:${r.campaign}`,
      name: r.campaign,
      platform: r.platform,
      leads: r.leads,
      note: [
        r.leads > 0 ? t('home.qualifiedShare', { pct: formatNumber(Math.round((r.qualified / r.leads) * 100)) }) : null,
        r.cost_per_lead !== null ? t('home.costPerLead', { value: formatMoneyCompact(r.cost_per_lead, 'SAR', i18n.language) }) : null,
      ].filter(Boolean).join(' · ') || null,
      to: `/leads?platform[]=${encodeURIComponent(r.platform)}`,
    }))
  const top = Math.max(1, ...rows.map((r) => r.leads))

  return (
    <section className="h-full rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-4 shadow-[var(--shadow-card)]" data-testid="home-performance">
      <div className="mb-2 flex items-center justify-between gap-2">
        <h2 className="t-card-title">{t('home.performance')}</h2>
        {canCampaigns && sourceRows.length > 0 && (
          <div className="flex items-center gap-0.5 rounded-full bg-[var(--color-chrome-fill)] p-1" role="group">
            {(['sources', 'campaigns'] as const).map((key) => (
              <button
                key={key}
                type="button"
                aria-pressed={view === key}
                onClick={() => setTab(key)}
                data-testid={`performance-${key}`}
                className={cn(
                  'min-h-8 rounded-full px-3 text-[0.875rem] transition-colors',
                  view === key ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
                )}
              >
                {t(`home.${key}`)}
              </button>
            ))}
          </div>
        )}
      </div>

      <ul className="space-y-1">
        {rows.map((row) => (
          <li key={row.key}>
            <Link to={row.to} className="pressable block rounded-lg px-1.5 py-1.5 hover:bg-[var(--color-surface-muted)]" data-testid="performance-row">
              <span className="flex items-center gap-2 text-[0.9375rem]">
                <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: platformColor(row.platform) }} />
                <span className="min-w-0 flex-1 truncate font-medium">{row.name}</span>
                <span className="font-bold tabular-nums" dir="ltr">{formatNumber(row.leads)}</span>
              </span>
              <span className="mt-1 block h-1.5 overflow-hidden rounded-full bg-[var(--color-surface-sunken)]" aria-hidden>
                <span className="block h-full rounded-full" style={{ width: `${Math.max(4, (row.leads / top) * 100)}%`, background: platformColor(row.platform) }} />
              </span>
              {row.note && <span className="t-caption mt-0.5 block truncate">{row.note}</span>}
            </Link>
          </li>
        ))}
      </ul>
    </section>
  )
}

/* ------------------------------------------------------ team, appointments */

function TeamAndAppointments({ command }: { command: CommandCenterData }) {
  const { t } = useTranslation()

  return (
    <section className="grid gap-3 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-4 shadow-[var(--shadow-card)] sm:grid-cols-2">
      {command.appointments_today.length > 0 && (
        <div data-testid="appointments-today">
          <h3 className="text-[0.9375rem] font-medium">{t('commandCenter.appointmentsToday')}</h3>
          <ul className="mt-1.5 space-y-1">
            {command.appointments_today.slice(0, 3).map((a) => (
              <li key={a.id} className="flex items-center gap-2 text-[0.875rem]">
                <span className="w-11 shrink-0 tabular-nums text-[var(--color-ink-muted)]">{formatClock(a.at)}</span>
                {a.lead_id ? (
                  <Link to={`/leads/${a.lead_id}`} className="min-w-0 flex-1 truncate hover:underline">{a.lead}</Link>
                ) : (
                  <span className="min-w-0 flex-1 truncate">{a.lead}</span>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}

      {command.workload.length > 0 && (
        <div data-testid="team-workload">
          <h3 className="text-[0.9375rem] font-medium">{t('commandCenter.workload')}</h3>
          <div className="mt-2 flex items-center">
            {command.workload.slice(0, 4).map((member) => (
              <span
                key={member.id}
                title={`${member.name} · ${member.open}`}
                className="-me-2 grid size-9 place-items-center rounded-full border-2 border-[var(--color-surface)] bg-[var(--brand-soft)] text-[0.8125rem] font-semibold text-[var(--brand)]"
              >
                {initials(member.name)}
              </span>
            ))}
            {command.workload.length > 4 && (
              <span className="ms-3 grid size-9 place-items-center rounded-full bg-[var(--brand)] text-[0.875rem] font-medium text-[var(--brand-contrast)]">
                +{command.workload.length - 4}
              </span>
            )}
          </div>
        </div>
      )}
    </section>
  )
}

/* ------------------------------------------------------------------ small */

/** A change against the previous period, in the reference's small green pill. */
function DeltaPill({ value, previous, invert = false }: { value: number; previous?: number | null; invert?: boolean }) {
  if (previous === undefined || previous === null || previous <= 0) return null

  const change = ((value - previous) / previous) * 100
  const good = invert ? change <= 0 : change >= 0

  return (
    <span
      className={cn(
        'inline-flex items-center rounded-full px-2.5 py-0.5 text-[0.875rem] font-semibold tabular-nums',
        // A change is a figure worth noticing, so it wears the copper: dark copper on its soft fill.
        good ? 'bg-[var(--accent-soft)] text-[var(--accent-text)] ring-1 ring-inset ring-[color-mix(in_srgb,var(--accent)_30%,transparent)]' : 'bg-[var(--color-danger)] text-white',
      )}
      data-testid="delta-pill"
      // The sign belongs before the number in either direction: in an RTL line
      // a bare "-84.6%" is reordered into "84.6%-".
      dir="ltr"
    >
      {change >= 0 ? '+' : ''}
      {change.toFixed(1)}%
    </span>
  )
}


/** The pill switch above the chart: a grey track, the chosen series filled green. */
function SeriesToggle({ value, onChange }: { value: FlowSeries; onChange: (next: FlowSeries) => void }) {
  const { t } = useTranslation()

  return (
    <div className="flex items-center gap-0.5 rounded-full bg-[var(--color-chrome-fill)] p-1" role="group" data-testid="series-toggle">
      {FLOW_SERIES.map((key) => (
        <button
          key={key}
          type="button"
          aria-pressed={value === key}
          onClick={() => onChange(key)}
          data-testid={`series-${key}`}
          className={cn(
            'rounded-full px-3 py-1.5 text-[0.875rem] transition-colors',
            value === key ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
          )}
        >
          {t(`charts.leadFlow.${key}`)}
        </button>
      ))}
    </div>
  )
}


/* ----------------------------------------------------------------- table */

/**
 * "Start with these", as the reference's payment history: a quiet header row,
 * then rows with a name and what is underneath it, a status with its dot, and
 * the action. The ranking is the work queue's own, so this list and
 * «اعمل الآن» cannot disagree about who is first.
 */
function RecommendedTable({ command, loading }: { command?: CommandCenterData; loading: boolean }) {
  const { t } = useTranslation()

  return (
    <section className="rounded-[var(--radius-card)] bg-[var(--color-surface)] px-5 pb-3 pt-4 shadow-[var(--shadow-card)]">
      <div className="flex items-start justify-between gap-2">
        <div>
          <h2 className="t-card-title">{t('commandCenter.recommended')}</h2>
          <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{t('commandCenter.recommendedHint')}</p>
        </div>
        <Link to="/work" className="chrome-circle !size-9" aria-label={t('dashboard.openQueue')}>
          <ArrowUpRight className="size-4 rtl:-scale-x-100" aria-hidden />
        </Link>
      </div>

      {loading || !command ? (
        <Skeleton className="mt-3 h-32" />
      ) : command.recommended.length === 0 ? (
        <p className="mt-3 text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="no-recommendations">
          {t('commandCenter.nothingToDo')}
        </p>
      ) : (
        <>
          <div className="mt-2 hidden grid-cols-[minmax(0,1.3fr)_minmax(0,1.6fr)_7rem_8rem] gap-3 px-2 text-[0.875rem] text-[var(--color-ink-muted)] sm:grid">
            <span>{t('commandCenter.colName')}</span>
            <span>{t('commandCenter.colReason')}</span>
            <span>{t('commandCenter.colStatus')}</span>
            <span>{t('commandCenter.colAction')}</span>
          </div>
          <ul className="mt-1" data-testid="recommended-list">
            {command.recommended.map((item) => (
              <li key={item.id}>
                <Link
                  to={`/leads/${item.id}`}
                  data-testid="recommended-item"
                  className="grid items-center gap-x-3 gap-y-0.5 rounded-[var(--radius-control)] px-2 py-2 text-[0.9375rem] hover:bg-[var(--color-surface-muted)] sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1.6fr)_7rem_8rem]"
                >
                  <span className="flex min-w-0 items-center gap-2.5">
                    <span className="grid size-8 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[0.8125rem] font-semibold text-[var(--brand)]" aria-hidden>
                      {initials(item.name)}
                    </span>
                    <span className="min-w-0">
                      <span className="block truncate font-medium">{item.name}</span>
                      {item.project && <span className="block truncate text-[0.8125rem] text-[var(--color-ink-subtle)]">{item.project}</span>}
                    </span>
                  </span>
                  <span className="truncate text-[var(--color-ink-muted)]">{item.reason}</span>
                  <span className="flex items-center gap-1.5">
                    <span aria-hidden className="size-2 rounded-full" style={{ background: URGENCY_DOT[item.urgency] }} />
                    {t(`work.urgency.${item.urgency}`)}
                  </span>
                  <span className="justify-self-start rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.875rem]">
                    {t(`work.action.${item.action}`)}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        </>
      )}
    </section>
  )
}
