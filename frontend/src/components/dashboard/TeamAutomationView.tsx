import { LifeBuoy } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { TEMPERATURE_COLOR } from '@/components/charts'
import { AreaTrend, Donut, RankBars, RingProgress } from '@/components/visual'
import { FunnelBoard } from '@/components/boards'
import { InterestBadge } from '@/components/visual/InterestBadge'
import type { ManagerData } from '@/features/manager'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { sees } from '@/lib/permissions'
import { can, useAuth } from '@/stores/auth'

/** The home board's second view: the team and what automation did for it. One payload, drawn as shapes. */
export function TeamAutomationView({ data }: { data: ManagerData }) {
  const { t, i18n } = useTranslation()
  const duration = managerDuration(t)
  const money = (v: number) => formatMoneyCompact(v, 'SAR', i18n.language)

  return (
    <div className="space-y-3" data-testid="manager-center">
      <div className="grid gap-3 lg:grid-cols-12">
        <Card className="lg:col-span-4" data-testid="manager-funnel">
          <CardBody>
            <h3 className="t-card-title mb-3">{t('manager.funnel')}</h3>
            {/* Lead → Qualified → Interested → Visit → Reservation → Won: each lead counted at every step it reached. */}
            <FunnelBoard
              testId="manager-re-funnel"
              stages={data.re_funnel
                ? (['leads', 'qualified', 'interested', 'visit', 'reservation', 'won'] as const).map((key) => ({ key, label: t(`manager.reFunnel.${key}`), count: data.re_funnel!.steps[key] }))
                : data.funnel.map((step) => ({ key: step.key, label: t(`campaigns.stage.${step.key}`), count: step.count }))}
            />
            {data.re_funnel && data.re_funnel.booked > 0 && (
              <p className="t-caption mt-2" data-testid="manager-visits-booked">{t('manager.visitsBooked', { count: data.re_funnel.booked })}</p>
            )}
          </CardBody>
        </Card>

        <Card className="lg:col-span-4" data-testid="manager-team">
          <CardBody>
            <h3 className="t-card-title mb-3">{t('manager.team')}</h3>
            {data.team.length === 0 ? (
              <p className="t-caption">—</p>
            ) : (
              <RankBars
                limit={6}
                items={data.team.map((member) => ({
                  key: member.id,
                  label: member.name,
                  value: member.won,
                  note: (
                    <span className="tabular-nums" dir="ltr">
                      {member.open} {t('manager.open')}
                      {member.overdue > 0 && <span className="ms-1.5 font-bold text-[var(--color-danger)]">· {member.overdue} {t('manager.late')}</span>}
                      {(member.sla_late ?? 0) > 0 && <span className="ms-1.5 font-bold text-[var(--color-danger)]" data-testid={`team-sla-late-${member.id}`}>· {member.sla_late} {t('manager.slaLate')}</span>}
                    </span>
                  ),
                }))}
              />
            )}
          </CardBody>
        </Card>

        <Card className="lg:col-span-4" data-testid="manager-temperature">
          <CardBody>
            <h3 className="t-card-title mb-3">{t('manager.temperature')}</h3>
            <Donut
              size={132}
              thickness={16}
              legend="side"
              segments={data.temperature.map((s) => ({ key: s.key, label: t(`temperature.${s.key}`), value: s.count, color: TEMPERATURE_COLOR[s.key], href: `/leads?temperature[]=${s.key}` }))}
            />
          </CardBody>
        </Card>
      </div>

      {data.interest && <InterestWaitingRow interest={data.interest} />}

      <AutomationRow data={data} duration={duration} money={money} />
    </div>
  )
}

/** Seconds as the shortest honest unit; a dash when there is nothing to measure. */
export function managerDuration(t: (key: string) => string) {
  return (seconds: number | null) => {
    if (seconds === null) return '—'
    if (seconds < 90) return `${seconds}${t('manager.unit.s')}`
    if (seconds < 5400) return `${Math.round(seconds / 60)}${t('manager.unit.m')}`
    if (seconds < 129_600) return `${Math.round(seconds / 3600)}${t('manager.unit.h')}`

    return `${Math.round(seconds / 86_400)}${t('manager.unit.d')}`
  }
}

/** Higher is better for coverage; lower is better for human work and for silent losses. */
const toneUp = (v: number | null) => (v === null ? 'neutral' : v >= 70 ? 'good' : v >= 40 ? 'warn' : 'bad') as 'good' | 'warn' | 'bad' | 'neutral'
const toneDown = (v: number | null) => (v === null ? 'neutral' : v <= 30 ? 'good' : v <= 60 ? 'warn' : 'bad') as 'good' | 'warn' | 'bad' | 'neutral'

/**
 * What automation is doing for the team: how many leads it reached, how many still needed a
 * person, how fast they qualify, what it rescued, what was lost to silence — and what each
 * kind of lead is worth. Rings first, numbers second.
 */
function AutomationRow({ data, duration, money }: { data: ManagerData; duration: (s: number | null) => string; money: (v: number) => string }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((state) => state.user)
  const a = data.automation
  const pct = (v: number | null) => (v === null ? '—' : `${formatNumber(v, i18n.language)}%`)
  const revenue = a.revenue_by_quality.filter((row) => row.revenue > 0)
  const COLOR: Record<string, string> = { ...TEMPERATURE_COLOR, unrated: 'var(--color-ink-subtle)' }

  const ring = (key: string, value: number | null, tone: 'good' | 'warn' | 'bad' | 'neutral', label: string, hint?: string) => (
    <div className="flex flex-col items-center gap-1 text-center" data-testid={`automation-${key}`} title={hint}>
      <RingProgress value={value ?? 0} size={84} thickness={9} tone={tone} label={label} testId={`ring-${key}`}>
        <span className="text-[1.125rem] font-extrabold tabular-nums" data-testid={`ring-${key}-value`}>{pct(value)}</span>
      </RingProgress>
      <span className="text-[0.9375rem] font-semibold">{label}</span>
    </div>
  )

  return (
    <div className="grid gap-3 lg:grid-cols-12">
      <Card className="lg:col-span-8" data-testid="manager-automation">
        <CardBody className="space-y-3">
          <h3 className="t-card-title">{t('manager.automation.title')}</h3>

          <div className="grid grid-cols-2 items-start gap-3 sm:grid-cols-4">
            {ring('coverage', a.coverage_percent, toneUp(a.coverage_percent), t('manager.automation.coverage'))}
            {ring('human', a.human_percent, toneDown(a.human_percent), t('manager.automation.human'))}
            {ring('lost', a.lost.percent, toneDown(a.lost.percent), t('manager.automation.lost'), t('manager.automation.lostHint', { count: a.lost.no_response, total: a.lost.total }))}
            <div className="flex flex-col items-center gap-1 text-center" data-testid="automation-qualify">
              <span className="grid size-[84px] place-items-center rounded-full bg-[var(--color-surface-muted)]">
                <span className="text-[1.25rem] font-extrabold tabular-nums" data-testid="automation-qualify-value">{duration(a.avg_seconds_to_qualify)}</span>
              </span>
              <span className="text-[0.9375rem] font-semibold">{t('manager.automation.qualify')}</span>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2" data-testid="automation-recovered">
            <LifeBuoy className="size-5 text-[var(--color-success)]" aria-hidden />
            <span className="text-[1rem] font-semibold">{t('manager.automation.recovered')}</span>
            <span className="rounded-full bg-[color-mix(in_srgb,var(--color-success)_16%,transparent)] px-2.5 py-0.5 text-[1rem] font-extrabold tabular-nums text-[var(--color-success)]" data-testid="automation-recovered-value">{formatNumber(a.recovered, i18n.language)}</span>
            {a.needs_human > 0 && (
              <span className="text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="automation-needs-human">· {t('manager.automation.needsHuman', { count: a.needs_human })}</span>
            )}
          </div>

          <div data-testid="automation-trend">
            <AreaTrend
              height={96}
              axes
              valueLabel={t('manager.automation.trend')}
              points={a.trend.map((point) => ({ label: point.date.slice(5), value: point.automated }))}
            />
          </div>
        </CardBody>
      </Card>

      {can.has(user, 'revenue.view') && sees(user, 'dashboard.chart.revenue_by_quality') && <Card className="lg:col-span-4" data-testid="manager-revenue-quality">
        <CardBody>
          <h3 className="t-card-title mb-3">{t('manager.automation.revenueByQuality')}</h3>
          {revenue.length === 0 ? (
            <p className="t-caption" data-testid="revenue-quality-empty">{t('manager.automation.noRevenue')}</p>
          ) : (
            <Donut
              size={132}
              thickness={16}
              legend="side"
              segments={revenue.map((row) => ({
                key: row.key,
                label: `${row.key === 'unrated' ? t('manager.automation.unrated') : t(`temperature.${row.key}`)} · ${money(row.revenue)}`,
                value: row.revenue,
                color: COLOR[row.key],
              }))}
            />
          )}
        </CardBody>
      </Card>}
    </div>
  )
}

/**
 * Interested leads right now, by how far along they are — and how many are waiting longer than
 * their window. The ring is the share still inside it: a manager reads one shape, not a table.
 */
function InterestWaitingRow({ interest }: { interest: NonNullable<ManagerData['interest']> }) {
  const { t } = useTranslation()
  const total = Object.values(interest.levels).reduce((sum, n) => sum + n, 0)
  const onTime = total > 0 ? Math.round(((total - interest.late) / total) * 100) : 100

  return (
    <Card data-testid="manager-interest">
      <CardBody className="flex flex-wrap items-center gap-x-5 gap-y-3">
        <div className="flex items-center gap-3">
          <RingProgress value={onTime} size={56} thickness={6} tone={interest.late > 0 ? 'bad' : 'good'} label={t('manager.interestTitle')} testId="manager-interest-ring">
            <span className="text-[0.875rem] font-extrabold tabular-nums" dir="ltr">{onTime}%</span>
          </RingProgress>
          <div className="leading-tight">
            <h3 className="t-card-title">{t('manager.interestTitle')}</h3>
            <p className="t-caption tabular-nums">
              <span className={cn('font-bold', interest.late > 0 && 'text-[var(--color-danger)]')} data-testid="manager-interest-late">{interest.late}</span> {t('manager.interestLate')}
              {interest.due_soon > 0 && <> · <span className="font-bold text-[var(--color-warning)]">{interest.due_soon}</span> {t('manager.interestDueSoon')}</>}
            </p>
          </div>
        </div>
        <ul className="flex flex-wrap gap-2">
          {(['reservation_ready', 'visit_ready', 'hot', 'interested'] as const).map((level) => (
            <li key={level} className="flex items-center gap-1.5">
              <InterestBadge level={level} testId={`manager-interest-${level}`} />
              <span className="text-[1.0625rem] font-bold tabular-nums">{interest.levels[level]}</span>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}
