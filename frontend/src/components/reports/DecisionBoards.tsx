import { useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, BadgeDollarSign, CalendarCheck, Clock3, Coins, Link2, Phone, PhoneCall, ShieldCheck, Target, TrendingUp, UserX, Users, Flame, MessageCircle, Reply, Info, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useKpis } from '@/features/kpis'
import { ErrorState, Skeleton } from '@/components/ui'
import { KpiCard } from '@/components/visual'
import { ChangePill, FunnelBoard, Hint, OptionChips, RankedRingBoard, type RankedRow } from '@/components/boards'
import { pctChange } from '@/components/boards/boardMath'
import { platformColor } from '@/components/charts'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import {
  DECISION_LEVELS, useDecision,
  type DecisionCohort, type DecisionFigure, type DecisionFilters, type DecisionLevel, type DecisionMetricKey, type DecisionPayload, type DecisionRow, type DecisionSurface,
} from '@/features/decision'
import type { Ctx } from './ReportSections'

/**
 * The decision surfaces, drawn from `/reports/decision/{surface}` — the same `DecisionMetrics` a live or a saved report
 * carries. A figure the server could not compute arrives null with a reason and shows a dash with the reason as a tooltip;
 * a real zero shows 0. Money the viewer may not see is not in the payload, so there is nothing here to hide.
 */

const ICON: Record<DecisionMetricKey, LucideIcon> = {
  attempt_coverage: PhoneCall, contact_rate: Reply, qualification_rate: Target, visit_rate: CalendarCheck, win_rate: TrendingUp, attribution_coverage: Link2,
  cpl: BadgeDollarSign, cost_per_qualified: Coins, cost_per_visit: Coins, cost_per_sale: Coins, roas: TrendingUp,
}
const RATES: DecisionMetricKey[] = ['attempt_coverage', 'contact_rate', 'qualification_rate', 'visit_rate', 'win_rate', 'attribution_coverage']
const COSTS: DecisionMetricKey[] = ['cpl', 'cost_per_qualified', 'cost_per_visit', 'cost_per_sale']
/** Each rate's parts, to draw its daily line from the series. */
const PARTS: Partial<Record<DecisionMetricKey, ['attempted' | 'reached' | 'qualified' | 'won', 'eligible']>> = {
  attempt_coverage: ['attempted', 'eligible'], contact_rate: ['reached', 'eligible'], qualification_rate: ['qualified', 'eligible'], win_rate: ['won', 'eligible'],
}
/** Where each count opens: the Leads list under the rule that is the same predicate. */
const OPENS: Record<string, string> = { awaiting_contact: 'awaiting_contact', overdue: 'overdue', reply_waiting: 'reply_waiting', hot_unassigned: 'hot_unassigned', unassigned: 'unassigned', needs_human: 'needs_human', no_reply_48h: 'no_reply_48h', due_today: 'due_today' }
const INVENTORY_ICON: Record<string, LucideIcon> = { awaiting_contact: Clock3, overdue: AlertTriangle, reply_waiting: Reply, hot_unassigned: Flame, unassigned: UserX, needs_human: Users, no_reply_48h: Phone, due_today: CalendarCheck }
const INVENTORY_TONE: Record<string, string> = { awaiting_contact: 'danger', overdue: 'danger', reply_waiting: 'warn', hot_unassigned: 'warn', unassigned: 'warn', needs_human: 'warn', no_reply_48h: 'neutral', due_today: 'neutral' }
const TONE_CLASS: Record<string, string> = {
  danger: 'bg-[color-mix(in_srgb,var(--color-danger)_9%,transparent)] text-[var(--color-danger)]',
  warn: 'bg-[color-mix(in_srgb,var(--color-warning,#f59e0b)_12%,transparent)] text-[var(--color-ink)]',
  neutral: 'bg-[var(--brand-soft)] text-[var(--brand-text)]',
}

export function useDecisionFormat(currency: string) {
  const { i18n } = useTranslation()

  return {
    num: (v: number | null | undefined) => (typeof v === 'number' ? formatNumber(v, i18n.language) : '—'),
    pct: (v: number | null | undefined) => (typeof v === 'number' ? `${v}%` : '—'),
    money: (v: number | null | undefined) => (typeof v === 'number' ? formatMoneyCompact(v, currency, i18n.language) : '—'),
  }
}

function figureText(key: DecisionMetricKey, f: DecisionFigure | undefined, fmt: ReturnType<typeof useDecisionFormat>): string {
  if (!f || f.value === null) return '—'
  if (RATES.includes(key)) return fmt.pct(f.value)
  if (key === 'roas') return `${f.value}×`

  return fmt.money(f.value)
}

/** The KPI cards of one cohort: each with its daily line, its parts in a tooltip, and the reason when it is a dash. */
export function DecisionKpis({ data, series, currency, keys }: { data: DecisionCohort; series?: DecisionPayload['series']; currency: string; keys?: DecisionMetricKey[] }) {
  const { t } = useTranslation()
  const fmt = useDecisionFormat(currency)
  const shown = (keys ?? [...RATES, ...COSTS, 'roas' as const]).filter((k) => k in data.metrics)

  if (shown.length === 0) return null

  return (
    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4" data-testid="decision-kpis">
      {shown.map((key) => {
        const f = data.metrics[key]
        const parts = PARTS[key]
        const spark = parts && series && series.length > 1 ? series.map((d) => (d[parts[1]] > 0 ? Math.round((d[parts[0]] / d[parts[1]]) * 100) : 0)) : undefined
        const was = data.previous === undefined ? undefined : data.previous?.metrics[key]
        const hint = f?.value === null && f.reason ? t(`decision.reason.${f.reason}`) : `${f?.numerator ?? 0} / ${f?.denominator ?? 0}`

        return (
          <KpiCard key={key} testId={`decision-${key}`} valueTestId={`decision-${key}-value`} label={t(`decision.metric.${key}`)} icon={ICON[key]}
            tone={COSTS.includes(key) || key === 'roas' ? 'good' : 'neutral'} spark={spark}
            value={<span className="inline-flex items-center gap-1" dir="ltr">{figureText(key, f, fmt)}{data.previous !== undefined && <ChangePill invert={COSTS.includes(key)} change={pctChange(f?.value ?? null, was?.value ?? null)} />}<Hint text={`${t(`decision.def.${key}`)} — ${hint}`} /></span>} />
        )
      })}
    </div>
  )
}

/** The report registry's component: the same cards, from the live or saved payload. */
export function DecisionMetricsSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const d = (ctx.data as unknown as { decision_metrics?: DecisionCohort }).decision_metrics

  if (!d) return null

  return (
    <section className="min-w-0 space-y-2" data-testid="shared-decision-metrics">
      <h2 className="t-card-title">{t('decision.title')}</h2>
      <DecisionKpis data={d} currency={ctx.data.report.currency} />
    </section>
  )
}

/** What is on the desk now: one card per decision, each opening the Leads list under the same rule. */
export function ActionCards({ inventory, scope }: { inventory: Record<string, number>; scope?: { project_id?: string; platform?: string } }) {
  // The count follows the project and platform on screen, so the list it opens must carry them, or the two numbers differ.
  const extra = `${scope?.project_id ? `&project_id=${encodeURIComponent(scope.project_id)}` : ''}${scope?.platform ? `&platform[]=${encodeURIComponent(scope.platform)}` : ''}`
  const { t, i18n } = useTranslation()
  const keys = Object.keys(OPENS).filter((k) => k in inventory)
  const kpis = useKpis()

  return (
    <div className="min-w-0 space-y-2">
    <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem] font-semibold" data-testid="decision-now-chip">{t('decision.nowChip')}<Hint text={t('decision.nowHint')} /></span>
    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4" data-testid="decision-actions">
      {keys.toSorted((a, b) => (inventory[b] > 0 ? 1 : 0) - (inventory[a] > 0 ? 1 : 0) || (INVENTORY_TONE[a] === 'danger' ? -1 : 1) - (INVENTORY_TONE[b] === 'danger' ? -1 : 1)).map((key) => {
        const Icon = INVENTORY_ICON[key]
        const n = inventory[key]

        return (
          <Link key={key} to={`/leads?view=${OPENS[key]}${extra}`} data-testid={`decision-action-${key}`} title={kpis[OPENS[key]]?.formula}
            className={`pressable flex min-w-0 items-center gap-2 rounded-xl px-3 py-2 ${n > 0 ? TONE_CLASS[INVENTORY_TONE[key]] : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)]'}`}>
            <Icon className="size-4 shrink-0" aria-hidden />
            <span className="min-w-0 truncate text-[0.8125rem] font-semibold" title={t(`decision.inventory.${key}`)}>{t(`decision.inventory.${key}`)}</span>
            {kpis[OPENS[key]] && <Info className="size-3.5 shrink-0 opacity-60" aria-hidden data-testid={`decision-action-${key}-def`} />}
            <span className="ms-auto text-[1.125rem] font-bold tabular-nums" dir="ltr">{formatNumber(n, i18n.language)}</span>
          </Link>
        )
      })}
    </div>
    </div>
  )
}

const FUNNEL_ORDER = ['leads', 'contacted', 'replied', 'qualified', 'interested', 'appointment', 'visit', 'reservation', 'negotiation', 'won']

function Funnel({ funnel }: { funnel: Record<string, number> }) {
  const { t } = useTranslation()

  return <FunnelBoard testId="decision-funnel" stages={FUNNEL_ORDER.filter((k) => k in funnel).map((k) => ({ key: k, label: t(`decision.step.${k}`), count: funnel[k] }))} />
}

function rowLabel(r: { name: string | null; key?: string | null; unattributed?: boolean }, t: (k: string) => string, level?: string): string {
  if (r.unattributed || (!r.name && !r.key)) return t('decision.unattributed')
  if (level === 'platform' && r.name) return t(`platforms.${r.name}`) === `platforms.${r.name}` ? r.name : t(`platforms.${r.name}`)

  return r.name ?? r.key ?? '—'
}

/** Rows of a breakdown as the ring + ranked board: counts add up, rates stay out of the ring, a thin sample is marked and never ranked. */
function RankedBreakdown({ rows, level, currency, testId }: { rows: DecisionRow[]; level?: string; currency: string; testId: string }) {
  const { t } = useTranslation()
  const fmt = useDecisionFormat(currency)
  const COLORS = ['var(--brand)', '#0ea5e9', '#f59e0b', '#10b981', '#8b5cf6', '#ef4444', '#14b8a6', '#6366f1']
  const hasCost = rows.some((r) => 'cpl' in r.metrics)
  const ranked: RankedRow[] = rows.map((r, i) => {
    const thin = r.low_sample
    const m = (k: DecisionMetricKey) => (thin ? null : r.metrics[k]?.value ?? null)

    return {
      key: r.key ?? `none-${i}`,
      label: rowLabel(r, t, level) + (thin ? ` · ${t('decision.thin')}` : ''),
      color: level === 'platform' && r.name ? platformColor(r.name) : COLORS[i % COLORS.length],
      values: { eligible: r.counts.eligible, qualified: r.counts.qualified, won: r.counts.won, attribution_coverage: m('attribution_coverage'), attempt_coverage: m('attempt_coverage'), qualification_rate: m('qualification_rate'), cpl: m('cpl') },
    }
  })

  return (
    <RankedRingBoard testId={testId} rows={ranked} initialMetric="eligible"
      metrics={[
        { key: 'eligible', label: t('decision.metric.leads'), format: fmt.num, additive: true },
        { key: 'qualified', label: t('decision.metric.qualified'), format: fmt.num, additive: true },
        { key: 'won', label: t('decision.metric.won'), format: fmt.num, additive: true },
        { key: 'attempt_coverage', label: t('decision.metric.attempt_coverage'), format: fmt.pct, additive: false },
        { key: 'qualification_rate', label: t('decision.metric.qualification_rate'), format: fmt.pct, additive: false },
        { key: 'attribution_coverage', label: t('decision.metric.attribution_coverage'), format: fmt.pct, additive: false },
        ...(hasCost ? [{ key: 'cpl', label: t('decision.metric.cpl'), format: fmt.money, additive: false }] : []),
      ]} />
  )
}

function AttributionGap({ problems, period }: { problems: NonNullable<DecisionPayload['attribution_problems']>; period?: { from: string; to: string } }) {
  const { t, i18n } = useTranslation()

  if (problems.length === 0) return null

  return (
    <div className="space-y-1.5" data-testid="decision-problems">
      <h3 className="t-card-title flex items-center gap-1"><AlertTriangle className="size-4 text-[var(--color-danger)]" aria-hidden />{t('decision.problems')}</h3>
      {problems.map((p) => (
        <Link key={p.platform} to={`/leads?platform[]=${p.platform}${period ? `&date_from=${period.from.slice(0, 10)}&date_to=${period.to.slice(0, 10)}` : ''}`} className="pressable flex min-w-0 items-center gap-2 rounded-xl bg-[var(--color-chrome-fill)] px-3 py-2">
          <span className="size-2.5 shrink-0 rounded-full" style={{ background: platformColor(p.platform) }} aria-hidden />
          <span className="min-w-0 truncate text-[0.875rem] font-semibold">{t(`platforms.${p.platform}`, { defaultValue: p.platform })}</span>
          <span className="ms-auto shrink-0 text-[0.875rem] font-bold tabular-nums text-[var(--color-danger)]" dir="ltr">{formatNumber(p.missing, i18n.language)} / {formatNumber(p.leads, i18n.language)}</span>
        </Link>
      ))}
    </div>
  )
}

function CommandBoard({ d, scope }: { d: DecisionPayload; scope?: { project_id?: string; platform?: string } }) {
  const { t } = useTranslation()
  const currency = d.meta.currency

  return (
    <div className="space-y-3" data-testid="decision-command">
      <DecisionKpis data={d} series={d.series} currency={currency} keys={['attempt_coverage', 'contact_rate', 'qualification_rate', 'attribution_coverage', 'cpl', 'cost_per_qualified', 'cost_per_sale', 'roas']} />
      {d.inventory && <ActionCards inventory={d.inventory} scope={scope} />}
      <div className="grid min-w-0 gap-3 lg:grid-cols-2">
        {d.funnel && <Funnel funnel={d.funnel} />}
        {d.sources && <RankedBreakdown rows={d.sources} level="platform" currency={currency} testId="decision-sources" />}
      </div>
      {d.attribution_problems && <AttributionGap problems={d.attribution_problems} period={d.meta} />}
      <p className="t-caption flex items-center gap-1"><ShieldCheck className="size-3.5" aria-hidden />{d.meta.from} → {d.meta.to}<Hint text={t('decision.cohortHint', { tz: d.meta.timezone, model: t(`decision.model.${d.meta.model}`) })} /></p>
    </div>
  )
}

function MarketingBoard({ d, level, onLevel }: { d: DecisionPayload; level: DecisionLevel; onLevel: (l: DecisionLevel) => void }) {
  const { t } = useTranslation()

  return (
    <div className="space-y-3" data-testid="decision-marketing">
      <DecisionKpis data={d} currency={d.meta.currency} keys={['attribution_coverage', 'attempt_coverage', 'qualification_rate', 'cpl', 'cost_per_qualified', 'roas']} />
      <OptionChips label={t('decision.level')} testId="decision-level" value={level} onChange={(k) => onLevel(k as DecisionLevel)} options={DECISION_LEVELS.map((k) => ({ key: k, label: t(`decision.levels.${k}`) }))} />
      <RankedBreakdown rows={(d.rows ?? []) as DecisionRow[]} level={level} currency={d.meta.currency} testId="decision-breakdown" />
    </div>
  )
}

function SalesBoard({ d, scope }: { d: DecisionPayload; scope?: { project_id?: string; platform?: string } }) {
  const { t } = useTranslation()
  const fmt = useDecisionFormat(d.meta.currency)
  const loss: RankedRow[] = (d.loss_reasons?.rows ?? []).map((r, i) => ({ key: r.key, label: r.label ?? t('decision.unspecified'), color: ['#ef4444', '#f59e0b', '#8b5cf6', '#0ea5e9', '#14b8a6'][i % 5], values: { count: r.count } }))

  return (
    <div className="space-y-3" data-testid="decision-sales">
      <DecisionKpis data={d} currency={d.meta.currency} keys={['qualification_rate', 'visit_rate', 'win_rate', 'contact_rate', 'cost_per_visit', 'cost_per_sale', 'roas']} />
      <div className="grid min-w-0 gap-3 lg:grid-cols-2">
        {d.funnel && <Funnel funnel={d.funnel} />}
        {loss.length > 0 && <RankedRingBoard testId="decision-loss" rows={loss} metrics={[{ key: 'count', label: t('decision.lost'), format: fmt.num, additive: true }]} />}
      </div>
      {d.inventory && <ActionCards inventory={d.inventory} scope={scope} />}
    </div>
  )
}

function TeamBoardDecision({ d }: { d: DecisionPayload }) {
  const { t } = useTranslation()
  const rows = (d.rows ?? []) as (DecisionCohort & { name: string | null; unassigned: boolean; sample: number; low_sample: boolean; owner_id: string | null })[]
  const asRows: DecisionRow[] = rows.map((r) => ({ ...r, key: r.owner_id, unattributed: r.unassigned }))

  return (
    <div className="space-y-2" data-testid="decision-team">
      <RankedBreakdown rows={asRows} currency={d.meta.currency} testId="decision-team-board" />
      <p className="t-caption flex items-center gap-1"><Users className="size-3.5" aria-hidden />{t('decision.minSample', { count: d.min_sample ?? 20 })}<Hint text={t('decision.fairHint')} /></p>
    </div>
  )
}

function WhatsappBoard({ d }: { d: DecisionPayload }) {
  const { t } = useTranslation()
  const fmt = useDecisionFormat(d.meta.currency)
  const w = d.whatsapp

  if (!w) return null

  return (
    <div className="grid grid-cols-2 gap-2 lg:grid-cols-4" data-testid="decision-whatsapp">
      <KpiCard testId="wa-clicks" label={t('decision.wa.clicks')} icon={Link2} tone="neutral" value={<span dir="ltr">{fmt.num(w.clicks)}</span>} />
      <KpiCard testId="wa-visitors" label={t('decision.wa.visitors')} icon={Users} tone="neutral" value={<span dir="ltr">{fmt.num(w.visitors)}</span>} />
      <KpiCard testId="wa-inbound" label={t('decision.wa.inbound')} icon={MessageCircle} tone="neutral"
        value={<span className="inline-flex items-center gap-1" dir="ltr">{fmt.num(w.inbound_messages)}{w.unavailable && <Hint text={t(`decision.reason.${w.unavailable}`)} />}</span>} />
      <KpiCard testId="wa-senders" label={t('decision.wa.senders')} icon={Reply} tone="neutral"
        value={<span className="inline-flex items-center gap-1" dir="ltr">{fmt.num(w.inbound_senders)}{w.unavailable && <Hint text={t(`decision.reason.${w.unavailable}`)} />}</span>} />
    </div>
  )
}

function HealthBoard({ d }: { d: DecisionPayload }) {
  const { t } = useTranslation()
  const fmt = useDecisionFormat(d.meta.currency)
  const h = d.health
  const origins: RankedRow[] = Object.entries(h?.origins ?? {}).map(([k, n]) => ({ key: k, label: t(`decision.origin.${k}`), color: k === 'paid_missing' ? '#ef4444' : k === 'untraceable' ? '#f59e0b' : 'var(--brand)', values: { count: n } }))

  return (
    <div className="space-y-3" data-testid="decision-health">
      <div className="grid grid-cols-3 gap-2">
        <KpiCard testId="health-no-project" label={t('decision.health.noProject')} icon={Link2} tone="neutral" value={<span dir="ltr">{fmt.num(h?.no_project)}</span>} />
        <KpiCard testId="health-no-owner" label={t('decision.health.noOwner')} icon={UserX} tone="neutral" value={<span dir="ltr">{fmt.num(h?.no_owner)}</span>} />
        <KpiCard testId="health-no-phone" label={t('decision.health.noPhone')} icon={Phone} tone="neutral" value={<span dir="ltr">{fmt.num(h?.no_phone)}</span>} />
      </div>
      <div className="grid min-w-0 gap-3 lg:grid-cols-2">
        <RankedRingBoard testId="decision-origins" rows={origins} metrics={[{ key: 'count', label: t('decision.metric.leads'), format: fmt.num, additive: true }]} />
        <AttributionGap problems={h?.problems ?? []} period={d.meta} />
      </div>
      <Link to="/integrations" className="t-caption underline">{t('decision.health.syncLink')}</Link>
    </div>
  )
}

/** One surface, loaded and drawn; the filters are the analytics screen's, applied on the server. */
export function DecisionSurfaceView({ surface, filters }: { surface: DecisionSurface; filters: DecisionFilters }) {
  const { t } = useTranslation()
  const [level, setLevel] = useState<DecisionLevel>('platform')
  const query = useDecision(surface, { ...filters, level })

  if (query.isError) return <ErrorState message={t('common.loadFailed')} onRetry={() => query.refetch()} />
  if (!query.data) return <Skeleton className="h-64 w-full" />

  const d = query.data

  return (
    <>
      {surface === 'command' && <CommandBoard d={d} scope={filters} />}
      {surface === 'marketing' && <MarketingBoard d={d} level={level} onLevel={setLevel} />}
      {surface === 'sales' && <SalesBoard d={d} scope={filters} />}
      {surface === 'team' && <TeamBoardDecision d={d} />}
      {surface === 'whatsapp' && <WhatsappBoard d={d} />}
      {surface === 'health' && <HealthBoard d={d} />}
    </>
  )
}

