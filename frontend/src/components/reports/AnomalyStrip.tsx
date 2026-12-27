import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, ArrowLeft, ArrowRight, Siren } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchInsights, type AnomalyKind } from '@/features/insights'
import { ChangePill, Hint } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { formatNumber } from '@/lib/format'

/** Where more of it is worse: the pill is red when it went up. */
const UP_IS_BAD: AnomalyKind[] = ['cpl_spike', 'no_response_spike', 'backlog_growth']

/**
 * What moved outside its normal range, beside the numbers it concerns: how far, which source moved it, and the real
 * list behind it. The figures come from the server's anomaly pass (nothing is judged in the browser); with nothing
 * unusual the strip is not drawn at all.
 */
export function AnomalyStrip({ enabled = true }: { enabled?: boolean }) {
  const { t, i18n } = useTranslation()
  const Arrow = i18n.dir() === 'rtl' ? ArrowLeft : ArrowRight
  const q = useQuery({ queryKey: ['insights'], queryFn: fetchInsights, staleTime: 2 * 60_000, enabled })

  const items = q.data?.anomalies ?? []

  if (!enabled || items.length === 0) return null

  return (
    <div className="flex min-w-0 flex-wrap items-center gap-1.5 border-b border-[var(--color-line)] px-3 py-2" data-testid="report-anomalies">
      <span className="inline-flex shrink-0 items-center gap-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">
        <AlertTriangle className="size-4" aria-hidden />{t('reports.anomalies')}<Hint text={t('reports.anomaliesHint')} />
      </span>
      {items.map((a) => {
        const Icon = a.severity === 'critical' ? Siren : AlertTriangle
        const body = (
          <>
            <Icon className="size-3.5 shrink-0" aria-hidden />
            <span className="min-w-0 truncate" title={t(`insights.anomaly.${a.kind}`)}>{t(`insights.anomaly.${a.kind}`)}{a.subject ? ` — ${a.subject}` : ''}</span>
            <ChangePill change={a.change_pct ?? null} invert={UP_IS_BAD.includes(a.kind)} />
            {a.driver && (
              <span className="inline-flex shrink-0 items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid={`anomaly-driver-${a.kind}`} title={t('insights.driver')}>
                <span aria-hidden className="size-2 rounded-full" style={{ background: platformColor(a.driver.platform) }} />
                {t(`platforms.${a.driver.platform}`, { defaultValue: a.driver.platform })}
                <b className="tabular-nums" dir="ltr">{formatNumber(a.driver.observed, i18n.language)}/{formatNumber(a.driver.expected, i18n.language)}</b>
              </span>
            )}
            {a.why && (
              <span className="inline-flex shrink-0 items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid={`anomaly-why-${a.kind}`} title={t('anomalyWhy.title', { days: a.why.baseline_days })}>
                <span className="rounded-full bg-[var(--brand-soft)] px-1.5 font-semibold text-[var(--brand)]">{t(`briefings.confidence.${a.why.confidence}`)}</span>
                {a.why.sample !== null && <b className="tabular-nums" dir="ltr">{formatNumber(a.why.sample, i18n.language)}</b>}
                {a.why.threshold !== null && a.why.threshold_unit === 'percent' && <b className="tabular-nums" dir="ltr">{formatNumber(a.why.threshold, i18n.language)}%</b>}
              </span>
            )}
            {a.href && <Arrow className="size-3.5 shrink-0 text-[var(--brand)]" aria-hidden />}
          </>
        )
        const cls = 'inline-flex min-w-0 max-w-full items-center gap-1.5 rounded-full border border-[var(--color-line)] bg-[var(--color-surface)] px-2.5 py-1 text-[0.8125rem]'

        return a.href
          ? <Link key={a.id} to={a.href} className={`${cls} hover:bg-[var(--color-chrome-fill)]`} data-testid={`report-anomaly-${a.kind}`} data-severity={a.severity}>{body}</Link>
          : <span key={a.id} className={cls} data-testid={`report-anomaly-${a.kind}`} data-severity={a.severity}>{body}</span>
      })}
    </div>
  )
}
