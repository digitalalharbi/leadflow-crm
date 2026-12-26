import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, ErrorState, MetricStrip, Skeleton } from '@/components/ui'
import { Hint, RankedRingBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { RingProgress } from '@/components/visual'
import { SERIES, OTHER } from '@/components/charts/palette'
import { coverageLink, fetchContactCoverage, type CoverageShare } from '@/features/contactCoverage'
import { formatNumber } from '@/lib/format'

/** Minutes as the shortest honest phrase: under an hour in minutes, then hours. */
function span(minutes: number | null, lang: string, unit: { min: string; hour: string }): string {
  if (minutes === null) return '—'
  if (minutes < 60) return `${formatNumber(Math.round(minutes), lang)} ${unit.min}`

  return `${formatNumber(Math.round((minutes / 60) * 10) / 10, lang)} ${unit.hour}`
}

/**
 * How the team works what arrives, as one board: the ring is "reached, of everything that came in", the bar under
 * it splits the same leads into reached / tried / never tried (each part opens its own list), the chips beside it
 * give the speed of the first attempt and the discipline numbers, and the ranked ring below is the people. Every
 * share carries its whole in a tooltip; a missing whole is a dash, never a zero.
 */
export function ContactCoverageBoard({ filters, translateError }: { filters: Record<string, unknown>; translateError: (e: unknown) => string }) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const from = typeof filters.date_from === 'string' ? filters.date_from : undefined
  const to = typeof filters.date_to === 'string' ? filters.date_to : undefined
  const project = typeof filters.project_id === 'string' ? filters.project_id : undefined
  const owner = typeof filters.assigned_to === 'string' ? filters.assigned_to : undefined

  const q = useQuery({
    queryKey: ['contact-coverage', from, to, project, owner],
    queryFn: () => fetchContactCoverage({ from, to, project, owner }),
  })

  if (q.isError) return <Card><ErrorState message={translateError(q.error)} onRetry={() => void q.refetch()} /></Card>
  if (q.isLoading || !q.data) return <Skeleton className="h-56" />

  const d = q.data
  const m = d.metrics
  const period = { from, to }
  const num = (v: number) => formatNumber(v, lang)
  const pct = (s: CoverageShare) => (s.value === null ? '—' : `${num(s.value)}%`)
  const whole = (s: CoverageShare) => (s.reason ? t(`coverage.reason.${s.reason}`) : t('coverage.of', { part: num(s.numerator), whole: num(s.denominator) }))

  const total = d.eligible
  const reached = m.successful_contact.numerator
  const attempted = m.attempt_coverage.numerator
  const triedOnly = Math.max(0, attempted - reached)
  const never = m.without_attempt.count
  const parts = [
    { key: 'reached', n: reached, color: 'var(--color-success, #16a34a)', href: coverageLink('reached', period, owner, project) },
    { key: 'tried', n: triedOnly, color: 'var(--color-warning, #f59e0b)', href: coverageLink('attempted', period, owner, project) },
    { key: 'never', n: never, color: 'var(--color-danger, #dc2626)', href: coverageLink('unattempted', period, owner, project) },
  ]

  const unit = { min: t('coverage.min'), hour: t('coverage.hour') }
  const speed = m.first_attempt_minutes
  const sampleHint = speed.reason ? t(`coverage.reason.${speed.reason}`) : t('coverage.sample', { count: speed.sample })
  const rows: RankedRow[] = d.by_owner.map((r, i) => ({
    key: r.owner?.id ?? `none${i}`,
    label: r.owner?.name ?? t('coverage.noOwner'),
    color: r.owner ? (SERIES[i] ?? OTHER) : OTHER,
    href: coverageLink('attempted', period, r.owner?.id, project),
    values: {
      leads: r.leads,
      attempted: r.attempted.value,
      reached: r.reached.value,
      qualification_rate: r.qualification_rate.value,
      visit_rate: r.visit_rate.value,
      close_rate: r.close_rate.value,
    },
  }))
  const rate = (v: number) => `${num(v)}%`
  const metrics: RankedMetric[] = [
    { key: 'leads', label: t('coverage.leads'), format: num },
    { key: 'attempted', label: t('coverage.attempted'), format: rate, additive: false },
    { key: 'reached', label: t('coverage.reached'), format: rate, additive: false },
    { key: 'qualification_rate', label: t('coverage.qualified'), format: rate, additive: false },
    { key: 'visit_rate', label: t('coverage.visit'), format: rate, additive: false },
    { key: 'close_rate', label: t('coverage.closed'), format: rate, additive: false },
  ]

  return (
    <div className="space-y-3" data-testid="contact-coverage">
      <Card><CardBody>
        <div className="flex flex-wrap items-center gap-4">
          <RingProgress value={m.successful_contact.value ?? 0} size={92} thickness={10} tone={m.successful_contact.value === null ? 'neutral' : 'good'} label={t('coverage.successful')} testId="coverage-ring">
            <span className="text-[1.25rem] font-bold tabular-nums" title={whole(m.successful_contact)}>{pct(m.successful_contact)}</span>
          </RingProgress>

          <div className="min-w-0 flex-1 basis-64 space-y-2">
            <div className="flex items-center gap-1 text-[0.9375rem] font-semibold">
              {t('coverage.successful')}<Hint text={t('coverage.successfulHint')} />
              <span className="ms-auto text-[0.8125rem] font-normal text-[var(--color-ink-muted)]" data-testid="coverage-total">{t('coverage.arrived', { count: total })}</span>
            </div>
            <div className="flex h-3 w-full overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" role="img" aria-label={t('coverage.split')} data-testid="coverage-split">
              {total > 0 && parts.map((p) => p.n > 0 && (
                <Link key={p.key} to={p.href} title={`${t(`coverage.part.${p.key}`)}: ${num(p.n)}`} style={{ width: `${(p.n / total) * 100}%`, background: p.color }} data-testid={`coverage-part-${p.key}`} />
              ))}
            </div>
            <div className="flex flex-wrap gap-x-4 gap-y-1 text-[0.8125rem]">
              {parts.map((p) => (
                <Link key={p.key} to={p.href} className="inline-flex items-center gap-1.5 hover:underline" data-testid={`coverage-legend-${p.key}`}>
                  <span aria-hidden className="size-2 rounded-full" style={{ background: p.color }} />
                  <span className="text-[var(--color-ink-muted)]">{t(`coverage.part.${p.key}`)}</span>
                  <b className="tabular-nums">{num(p.n)}</b>
                </Link>
              ))}
            </div>
          </div>
        </div>

        <MetricStrip
          className="mt-3"
          testId="coverage-metrics"
          items={[
            { key: 'cov-coverage', label: t('coverage.attemptCoverage'), value: pct(m.attempt_coverage), hint: whole(m.attempt_coverage) },
            { key: 'cov-reach', label: t('coverage.reachOfTried'), value: pct(m.reached_of_attempted), hint: whole(m.reached_of_attempted) },
            { key: 'cov-median', label: t('coverage.median'), value: span(speed.median, lang, unit), hint: sampleHint },
            { key: 'cov-p90', label: t('coverage.p90'), value: span(speed.p90, lang, unit), hint: sampleHint },
            { key: 'cov-reply', label: t('coverage.replyRate'), value: pct(m.reply_rate), hint: m.reply_rate.reason ? t(`coverage.reason.${m.reply_rate.reason}`) : `${whole(m.reply_rate)} — ${t('coverage.replyHint', { days: m.reply_rate.window_days })}`, href: coverageLink('cohort_replied', period, owner, project) },
            { key: 'cov-firstreply', label: t('coverage.firstReply'), value: span(m.first_reply_minutes.median, lang, unit), hint: m.first_reply_minutes.reason ? t(`coverage.reason.${m.first_reply_minutes.reason}`) : t('coverage.sample', { count: m.first_reply_minutes.sample }) },
            { key: 'cov-unanswered', label: t('coverage.unanswered'), value: m.reply_rate.reason ? '—' : num(m.unanswered.count), tone: m.unanswered.count > 0 ? 'bad' : 'neutral', href: coverageLink('cohort_unanswered', period, owner, project) },
            { key: 'cov-overdue', label: t('coverage.overdue'), value: num(m.overdue.count), tone: m.overdue.count > 0 ? 'bad' : 'neutral', hint: t('coverage.overdueHint') },
            { key: 'cov-followups', label: t('coverage.followUps'), value: pct(m.follow_up_compliance), hint: whole(m.follow_up_compliance) },
          ]}
        />
      </CardBody></Card>

      {rows.length > 0 && <Card><CardBody><RankedRingBoard rows={rows} metrics={metrics} initialMetric="leads" testId="coverage-owners" /></CardBody></Card>}
    </div>
  )
}
