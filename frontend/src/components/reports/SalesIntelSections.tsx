import { useState } from 'react'
import { Activity, Clock3, Hourglass, Medal, Percent, Sparkles, Target, Timer, Users, UserCheck, Coins, BadgeDollarSign, ListChecks, Bot, HandHelping } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, MetricStrip } from '@/components/ui'
import { KpiCard, RingProgress } from '@/components/visual'
import { Hint, OptionChips, RankedRingBoard, TrendsBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { platformColor } from '@/components/charts'
import type { IntelDimension, IntelKey, IntelRow } from '@/features/reportShares'
import type { Ctx } from './ReportSections'

/**
 * Sales intelligence, drawn from the same payload on analytics, in a live report, in a saved one and in the
 * preview: the server decides what is in it (money a viewer may not see is not sent), and these only draw it.
 * A figure that cannot be known arrives as null and shows a dash — never a zero, never a fall.
 */

export const INTEL_ORDER: IntelKey[] = ['conversion_rate', 'qualification_rate', 'quality', 'response_minutes', 'cycle_days', 'cpl', 'cost_per_opportunity', 'revenue', 'avg_deal', 'leads', 'qualified', 'opportunities', 'won']

const ICON: Record<IntelKey, LucideIcon> = {
  conversion_rate: Percent, qualification_rate: Target, quality: Medal, response_minutes: Timer, cycle_days: Hourglass,
  cpl: BadgeDollarSign, cost_per_opportunity: Coins, revenue: Coins, avg_deal: Coins, leads: Users, qualified: Sparkles, opportunities: Activity, won: UserCheck,
}
/** Lower is better: what the company pays and how long people wait. */
const LOWER_IS_BETTER: IntelKey[] = ['cpl', 'cost_per_opportunity', 'response_minutes', 'cycle_days']
const MONEY: IntelKey[] = ['cpl', 'cost_per_opportunity', 'revenue', 'avg_deal']
const PERCENT: IntelKey[] = ['conversion_rate', 'qualification_rate']

const PALETTE = ['var(--brand)', '#0ea5e9', '#f59e0b', '#10b981', '#8b5cf6', '#ef4444', '#14b8a6', '#6366f1']

/** How each figure is written; one place, so the card, the board and the ranking say the same thing. */
export function useIntelFormat(ctx: Ctx) {
  const { t } = useTranslation()

  return (key: IntelKey) => (v: number): string =>
    MONEY.includes(key) ? ctx.money(v)
      : PERCENT.includes(key) ? `${v}%`
        : key === 'response_minutes' ? t('reportView.minutes', { count: v })
          : key === 'cycle_days' ? t('reportView.days', { count: v })
            : ctx.num(v)
}

/** The headline figures: this period against the one before (the third board) when the report compares, plain cards when it does not. */
export function SalesIntelSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const d = ctx.data.sales_intel
  const fmt = useIntelFormat(ctx)

  if (!d) return null

  const keys = INTEL_ORDER.filter((k) => k in d.figures)

  if (keys.length === 0) return null

  return (
    <Card data-testid="shared-sales-intel"><CardBody>
      <h2 className="t-card-title mb-3">{t('reportView.intel.title')}</h2>
      {d.previous ? (
        <TrendsBoard
          testId="sales-intel-board"
          currentLabel={`${ctx.data.report.from} → ${ctx.data.report.to}`}
          previousLabel={ctx.data.report.previous ? `${ctx.data.report.previous.from} → ${ctx.data.report.previous.to}` : '—'}
          rows={keys.map((k) => ({ key: k, label: t(`share.metric.${k}`), current: d.figures[k], previous: d.previous?.[k], format: fmt(k), invert: LOWER_IS_BETTER.includes(k) }))}
        />
      ) : (
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4" data-testid="sales-intel-cards">
          {keys.map((k) => {
            const v = d.figures[k]

            return (
              <KpiCard key={k} testId={`intel-${k}`} valueTestId={`intel-${k}-value`} label={t(`share.metric.${k}`)} icon={ICON[k]} tone={MONEY.includes(k) ? 'good' : 'neutral'}
                value={<span dir="ltr">{typeof v === 'number' ? fmt(k)(v) : '—'}</span>} />
            )
          })}
        </div>
      )}
    </CardBody></Card>
  )
}

const DIMENSIONS: IntelDimension[] = ['platform', 'campaign', 'rep']

/** The same figures by source, campaign and person: one ring and ranking, the dimension chosen with chips. */
export function SalesBreakdownSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const d = ctx.data.sales_breakdown
  const fmt = useIntelFormat(ctx)
  const [by, setBy] = useState<IntelDimension>('platform')

  if (!d) return null

  const rows = d[by] ?? []
  const present = INTEL_ORDER.filter((k) => rows.some((r) => k in r))
  const metrics: RankedMetric[] = present.map((k) => ({ key: k, label: t(`share.metric.${k}`), format: fmt(k) }))
  const ranked: RankedRow[] = rows.map((r: IntelRow, i) => ({
    key: `${by}-${r.key ?? 'none'}-${i}`,
    label: r.key === null && by !== 'rep' ? t('reportView.intel.unknown') : by === 'platform' ? t(`platforms.${r.key}`, { defaultValue: r.label ?? r.key ?? '' }) : r.label ?? t('reportView.intel.unassigned'),
    color: by === 'rep' ? PALETTE[i % PALETTE.length] : platformColor(r.platform ?? r.key),
    values: r as unknown as Record<string, number | null>,
  }))

  return (
    <Card data-testid="shared-sales-breakdown"><CardBody>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 className="t-card-title">{t('reportView.intel.breakdown')}</h2>
        <OptionChips label={t('reportView.intel.by')} testId="sales-breakdown-by" value={by} onChange={(k) => setBy(k as IntelDimension)} options={DIMENSIONS.map((k) => ({ key: k, label: t(`reportView.intel.dim.${k}`) }))} />
      </div>
      {metrics.length > 0 ? <RankedRingBoard key={by} rows={ranked} metrics={metrics} initialMetric={present.includes('leads') ? 'leads' : present[0]} testId="sales-breakdown-board" /> : <p className="py-6 text-center text-[var(--color-ink-muted)]">—</p>}
    </CardBody></Card>
  )
}

/** Why leads were lost, by the reason a person chose. */
export function LossReasonsSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const d = ctx.data.loss_reasons

  if (!d) return null

  const metrics: RankedMetric[] = ([
    { key: 'count', label: t('reportView.intel.lostCount'), format: (v) => ctx.num(v) },
    { key: 'share', label: t('reportView.intel.lostShare'), format: (v) => `${v}%` },
  ] as RankedMetric[]).filter((m) => d.rows.some((r) => (r as Record<string, unknown>)[m.key] !== undefined))
  const ranked: RankedRow[] = d.rows.map((r, i) => ({ key: r.key, label: r.label ?? t('reportView.intel.unspecified'), color: PALETTE[i % PALETTE.length], values: { count: r.count ?? null, share: r.share ?? null } }))

  return (
    <Card data-testid="shared-loss-reasons"><CardBody>
      <h2 className="t-card-title mb-3">{t('reportView.intel.lossTitle')}</h2>
      {d.rows.length === 0 ? <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="loss-reasons-empty">—</p> : <RankedRingBoard rows={ranked} metrics={metrics} testId="loss-reasons-board" />}
    </CardBody></Card>
  )
}

/**
 * What automation did against what people did, drawn as three separate groups because they are three different
 * things: events (actions), leads (people) and tasks (follow-ups). They are never added. Time saved is an estimate,
 * and the minutes it assumes per action are one hover away.
 */
export function AutomationShareSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const d = ctx.data.automation_share

  if (!d) return null

  const groups: { key: 'events' | 'leads' | 'tasks'; icon: LucideIcon; items: [string, number | undefined][] }[] = [
    { key: 'events', icon: Bot, items: [['automated', d.events?.automated], ['human', d.events?.human], ['failed', d.events?.failed], ['waiting_for_person', d.events?.waiting_for_person]] },
    { key: 'leads', icon: Users, items: [['worked', d.leads?.worked], ['handed_to_person', d.leads?.handed_to_person]] },
    { key: 'tasks', icon: ListChecks, items: [['open', d.tasks?.open], ['overdue', d.tasks?.overdue]] },
  ]
  const assumption = Object.entries(d.assumption ?? {}).map(([type, minutes]) => `${t(`automation.action_.${type}`, { defaultValue: type })}: ${t('reportView.minutes', { count: minutes })}`).join(' · ')

  return (
    <Card data-testid="shared-automation-share"><CardBody>
      <h2 className="t-card-title mb-3">{t('reportView.intel.automationTitle')}</h2>
      <div className="flex flex-wrap items-center gap-5">
        {'share' in d && (
          <div className="text-center">
            <RingProgress size={96} thickness={10} value={d.share ?? 0} tone="good" label={t('reportView.intel.share')}>
              <span className="text-[1rem] font-bold tabular-nums" dir="ltr" data-testid="automation-share-value">{d.share === null || d.share === undefined ? '—' : `${d.share}%`}</span>
            </RingProgress>
            <p className="t-caption mt-1">{t('reportView.intel.share')}</p>
          </div>
        )}
        {'takeover_rate' in d && (
          <div className="text-center">
            <RingProgress size={72} thickness={8} value={d.takeover_rate ?? 0} tone="warn" label={t('reportView.intel.takeover')}>
              <span className="text-[0.9375rem] font-bold tabular-nums" dir="ltr" data-testid="automation-takeover-value">{d.takeover_rate === null || d.takeover_rate === undefined ? '—' : `${d.takeover_rate}%`}</span>
            </RingProgress>
            <p className="t-caption mt-1 flex items-center justify-center gap-0.5"><HandHelping className="size-3" aria-hidden />{t('reportView.intel.takeover')}</p>
          </div>
        )}
        {'estimated_minutes' in d && (
          <div className="rounded-xl bg-[var(--color-surface-muted)] px-4 py-2 text-center" data-testid="automation-saved">
            <p className="t-metric flex items-center justify-center gap-1" dir="ltr"><Clock3 className="size-4 text-[var(--brand)]" aria-hidden />{d.estimated_minutes === null || d.estimated_minutes === undefined ? '—' : t('reportView.minutes', { count: d.estimated_minutes })}</p>
            <p className="t-caption flex items-center justify-center gap-0.5">{t('reportView.intel.saved')} <Hint text={t('reportView.intel.estimateHint', { assumption: assumption || '—' })} /></p>
          </div>
        )}
      </div>
      <div className="mt-3 space-y-2">
        {groups.filter((g) => g.items.some(([, v]) => v !== undefined)).map((g) => (
          <div key={g.key} className="flex min-w-0 items-stretch gap-2" data-testid={`automation-group-${g.key}`}>
            <span className="flex w-20 shrink-0 items-center gap-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]"><g.icon className="size-3.5 shrink-0 text-[var(--brand)]" aria-hidden /><span className="truncate" title={t(`reportView.intel.unit.${g.key}`)}>{t(`reportView.intel.unit.${g.key}`)}</span></span>
            <MetricStrip
              className="min-w-0 flex-1"
              items={g.items.filter(([, v]) => v !== undefined).map(([k, v]) => ({
                key: `automation-${g.key}-${k}`,
                label: t(`reportView.intel.item.${k}`),
                value: <span dir="ltr" data-testid={`automation-${g.key}-${k}`}>{ctx.num(v)}</span>,
                tone: (k === 'failed' || k === 'overdue') && (v ?? 0) > 0 ? 'bad' as const : 'neutral' as const,
              }))}
            />
          </div>
        ))}
      </div>
    </CardBody></Card>
  )
}
