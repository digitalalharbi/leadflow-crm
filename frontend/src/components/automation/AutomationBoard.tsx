import { useState, type ReactNode } from 'react'
import {
  AlertTriangle, CalendarCheck, CircleSlash, Repeat, Send, ShieldCheck, UserRound, Zap,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, MetricPill } from '@/components/ui'
import { ChangePill, FunnelBoard, Hint, OptionChips, pctChange } from '@/components/boards'
import { AreaTrend, Donut, RingProgress, type DonutSegment } from '@/components/visual'
import type { AutomationSummary, HistoryResult } from '@/features/automation'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { useIsPhone } from '@/hooks/useIsPhone'
import { FailureCards } from './FailureCards'

type CardKey = keyof AutomationSummary['cards']
export type Drill = HistoryResult | 'rules' | 'leads' | ''

/** One tile per number; `invert` marks the figures where more is worse (the change pill turns red on a rise). */
const TILES: Array<{ key: CardKey; icon: LucideIcon; tone: 'brand' | 'warning' | 'danger' | 'neutral'; drill: Drill; invert?: boolean }> = [
  { key: 'all_actions', icon: Zap, tone: 'brand', drill: '' },
  { key: 'auto_contacted', icon: Send, tone: 'brand', drill: 'completed' },
  { key: 'follow_ups', icon: Repeat, tone: 'brand', drill: 'completed' },
  { key: 'qualified', icon: ShieldCheck, tone: 'brand', drill: 'leads' },
  { key: 'appointments', icon: CalendarCheck, tone: 'brand', drill: 'leads' },
  { key: 'needs_human', icon: UserRound, tone: 'warning', drill: 'needs_human', invert: true },
  { key: 'failed', icon: AlertTriangle, tone: 'danger', drill: 'failed', invert: true },
  { key: 'inactive_rules', icon: CircleSlash, tone: 'neutral', drill: 'rules', invert: true },
]

const TILE_TINT: Record<string, string> = {
  brand: 'bg-[color-mix(in_srgb,var(--brand)_12%,transparent)] text-[var(--brand)]',
  warning: 'bg-[color-mix(in_srgb,var(--color-warning)_15%,transparent)] text-[color-mix(in_srgb,var(--color-warning)_80%,black)]',
  danger: 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]',
  neutral: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
}

export type ChartKey = 'activity' | 'humanVsAuto' | 'followUps' | 'funnel' | 'qualification'

/**
 * The automation overview as ONE board: the period, the success ring beside eight numbers that each carry
 * their change against the period before and open the rows behind them, and a single chart panel whose
 * chips switch between what the rules did, human against automatic, follow-ups, the funnel and the
 * qualification split. It replaces seven stacked cards; every figure still drills into the history.
 */
export function AutomationBoard({
  data, onDrill, days, onDays, activity,
}: {
  data: AutomationSummary
  onDrill: (target: Drill, reason?: string) => void
  days: number
  onDays: (days: number) => void
  /** The per-rule activity chart, drawn by the page that owns the insights query; the chip appears only when there is one. */
  activity?: ReactNode
}) {
  const { t, i18n } = useTranslation()
  const phone = useIsPhone()
  const [chart, setChart] = useState<ChartKey | ''>('')
  // The per-rule activity is the first view when it exists; it arrives after the summary, so the default is worked out each time.
  const view: ChartKey = chart === '' || (chart === 'activity' && !activity) ? (activity ? 'activity' : 'humanVsAuto') : chart

  const day = (date: string) =>
    new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short' }).format(new Date(date))

  const qualification: DonutSegment[] = [
    { key: 'qualified', label: t('qualification.status.qualified'), value: data.qualification.qualified ?? 0, color: 'var(--brand)' },
    { key: 'partially_qualified', label: t('qualification.status.partially_qualified'), value: data.qualification.partially_qualified ?? 0, color: 'var(--color-warning)' },
    { key: 'unqualified', label: t('qualification.status.unqualified'), value: data.qualification.unqualified ?? 0, color: 'var(--color-ink-subtle)' },
  ]

  // A ring that reads 100% beside a pile of failed steps misleads: while anything is stuck on setup the headline counts those steps too.
  const waitingOnSetup = (data.failures?.setup ?? 0) > 0
  const rate = waitingOnSetup ? (data.success_rate_with_setup ?? data.success_rate) : data.success_rate
  const failed = data.cards.failed.value
  // Never green while anything failed.
  const ringTone = rate === null || rate === undefined ? 'neutral' : rate >= 90 && failed === 0 ? 'good' : rate >= 50 ? 'warn' : 'bad'

  const chartChips = [
    ...(activity ? [{ key: 'activity', label: t('automation.ctr.activity') }] : []),
    { key: 'humanVsAuto', label: t('automation.chart.humanVsAuto') },
    { key: 'followUps', label: t('automation.chart.followUps') },
    { key: 'funnel', label: t('automation.ctr.funnel') },
    { key: 'qualification', label: t('automation.chart.qualification') },
  ]

  return (
    <div className="space-y-3" data-testid="automation-kpis">
      <Card>
        <CardBody className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="t-card-title flex items-center gap-1">{t('automation.summaryTitle')}</h2>
            <div className="flex min-w-0 max-w-full flex-wrap items-center gap-2">
              {/* Honest by construction: no data, no figure; with data it is labelled an estimate. */}
              <span data-testid="automation-workload" className="inline-flex min-w-0 max-w-full items-center gap-1.5">
                <MetricPill
                  label={t('automation.workload.title')}
                  value={<span data-testid="workload-minutes">{data.workload?.estimated_minutes == null ? '—' : t('automation.workload.minutes', { n: formatNumber(data.workload.estimated_minutes, i18n.language) })}</span>}
                  tone="neutral"
                />
                <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-semibold tabular-nums text-[var(--color-ink-muted)]" dir="ltr" title={t('automation.workload.estimate')} data-testid="workload-share">
                  {data.workload?.share == null ? '—' : `${data.workload.share}%`}
                </span>
              </span>
              <OptionChips
                label={t('automation.period')}
                testId="automation-period"
                value={String(days)}
                onChange={(key) => onDays(Number(key))}
                options={[1, 7, 30].map((d) => ({ key: String(d), label: t(`automation.period_${d}`) }))}
              />
            </div>
          </div>

          <div className="grid gap-3 lg:grid-cols-[auto_minmax(0,1fr)]">
            {/* The hint is a button of its own, so it sits beside the drill-down button, never inside it. */}
            <div className="flex flex-col items-center justify-center gap-1.5 rounded-[var(--radius-card)] bg-[var(--color-surface-muted)] p-3 max-sm:flex-row max-sm:justify-between max-sm:p-2 lg:w-44">
              <span className="flex items-center gap-1 text-[0.875rem] font-semibold">{t('automation.chart.success')}<Hint text={t('automation.chart.successHint')} /></span>
              <button
                type="button"
                onClick={() => onDrill(failed > 0 ? 'failed' : '')}
                className="pressable flex w-full flex-col items-center gap-1.5 rounded-[var(--radius-control)] max-sm:w-auto max-sm:flex-row max-sm:gap-3"
                data-testid="automation-success"
              >
              <RingProgress value={rate ?? 0} size={phone ? 60 : 104} thickness={phone ? 8 : 11} tone={ringTone} label={t('automation.chart.success')}>
                <span className={cn('font-extrabold tabular-nums', phone ? 'text-[1.0625rem]' : 'text-[1.5rem]')} dir="ltr">{rate === null || rate === undefined ? '—' : `${rate}%`}</span>
              </RingProgress>
              <span data-testid="automation-failed" className={cn('text-[0.8125rem] font-semibold tabular-nums', failed > 0 && 'text-[var(--color-danger)]')}>
                {t('automation.chart.failed')} · {formatNumber(failed, i18n.language)}
              </span>
              </button>
            </div>

            <div className="grid auto-rows-fr grid-cols-2 gap-2 md:grid-cols-4">
              {TILES.map(({ key, icon: Icon, tone, drill, invert }) => {
                const card = data.cards[key]

                return (
                  <button
                    key={key}
                    type="button"
                    onClick={() => onDrill(drill)}
                    className={cn('pressable flex min-w-0 flex-col gap-1 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2.5 text-start hover:border-[var(--brand)]', (key === 'failed' || key === 'inactive_rules') && 'max-sm:hidden')}
                    data-testid={`card-${key}`}
                    title={t(`automation.card.${key}`)}
                  >
                    <span className="flex min-w-0 items-center gap-1.5">
                      <span className={cn('grid size-6 shrink-0 place-items-center rounded-full', TILE_TINT[tone])} aria-hidden><Icon className="size-3.5" /></span>
                      <span className="min-w-0 flex-1 truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={t(`automation.card.${key}`)}>{t(`automation.card.${key}`)}</span>
                    </span>
                    <span className="flex items-end justify-between gap-1">
                      <span className="text-[1.5rem] font-extrabold leading-none tabular-nums">{formatNumber(card.value, i18n.language)}</span>
                      <ChangePill change={pctChange(card.value, card.previous)} invert={invert} />
                    </span>
                  </button>
                )
              })}
            </div>
          </div>
        </CardBody>
      </Card>

      {data.failures && data.failures.by_reason.length > 0 && (
        <FailureCards rows={data.failures.by_reason} rtl={i18n.dir() === 'rtl'} onDrill={(group) => onDrill('failed', group)} />
      )}

      <Card>
        <CardBody className="space-y-2">
          <OptionChips label={t('automation.ctr.view')} testId="automation-chart-chips" value={view} onChange={(key) => setChart(key as ChartKey)} options={chartChips} />
          {view === 'activity' && activity}
          {view === 'humanVsAuto' && (
            <AreaTrend
              testId="automation-human-vs-auto"
              height={220}
              axes
              valueLabel={t('automation.chart.automated')}
              previousLabel={t('automation.chart.human')}
              points={data.human_vs_automated.map((p) => ({ label: day(p.date), value: p.automated, previous: p.human }))}
            />
          )}
          {view === 'followUps' && (
            <AreaTrend
              testId="automation-follow-ups"
              height={220}
              axes
              valueLabel={t('automation.chart.followUps')}
              points={data.follow_up_trend.map((p) => ({ label: day(p.date), value: p.value }))}
            />
          )}
          {view === 'funnel' && (
            <FunnelBoard
              testId="automation-funnel"
              stages={data.funnel.map((step) => ({ key: step.key, label: t(`automation.funnel.${step.key}`), count: step.count }))}
            />
          )}
          {view === 'qualification' && <Donut size={140} thickness={16} legend="side" segments={qualification} testId="automation-qualification" />}
        </CardBody>
      </Card>
    </div>
  )
}
