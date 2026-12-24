import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, ErrorState, Skeleton } from '@/components/ui'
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

  const chip = (key: string, label: string, value: string, hint: string, tone: 'ok' | 'warn' | 'none' = 'none') => (
    <div key={key} data-testid={`coverage-chip-${key}`} className="flex min-w-0 flex-col rounded-xl bg-[var(--color-chrome-fill)] px-3 py-2">
      <span className="flex items-center gap-1 truncate text-[0.8125rem] text-[var(--color-ink-muted)]">{label}<Hint text={hint} /></span>
      <span className={`text-[1.125rem] font-bold tabular-nums ${tone === 'warn' ? 'text-[var(--color-danger,#dc2626)]' : ''}`}>{value}</span>
    </div>
  )

  const unit = { min: t('coverage.min'), hour: t('coverage.hour') }
  const speed = m.first_attempt_minutes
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

        <div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
          {chip('coverage', t('coverage.attemptCoverage'), pct(m.attempt_coverage), whole(m.attempt_coverage))}
          {chip('reach', t('coverage.reachOfTried'), pct(m.reached_of_attempted), whole(m.reached_of_attempted))}
          {chip('median', t('coverage.median'), span(speed.median, lang, unit), speed.reason ? t(`coverage.reason.${speed.reason}`) : t('coverage.sample', { count: speed.sample }))}
          {chip('p90', t('coverage.p90'), span(speed.p90, lang, unit), speed.reason ? t(`coverage.reason.${speed.reason}`) : t('coverage.sample', { count: speed.sample }))}
          {chip('overdue', t('coverage.overdue'), num(m.overdue.count), t('coverage.overdueHint'), m.overdue.count > 0 ? 'warn' : 'none')}
          {chip('followups', t('coverage.followUps'), pct(m.follow_up_compliance), whole(m.follow_up_compliance))}
        </div>
      </CardBody></Card>

      {rows.length > 0 && <Card><CardBody><RankedRingBoard rows={rows} metrics={metrics} initialMetric="leads" testId="coverage-owners" /></CardBody></Card>}
    </div>
  )
}
