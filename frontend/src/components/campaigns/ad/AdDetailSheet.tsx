import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, DetailSheet, MetricStrip } from '@/components/ui'
import type { AdDetailData } from '@/features/adHierarchy'
import { formatDate, formatNumber } from '@/lib/format'

const SHOWN = ['reach', 'frequency', 'video_views', 'video_quartiles', 'video_completion', 'avg_watch_time', 'bid_strategy'] as const

/**
 * The rest of one ad, one press away: budget and its remainder, the schedule, the daily spend as small bars, and for each
 * metric we do not show whether the platform can give it and whether we keep it. A missing figure is a dash with its reason.
 */
export function AdDetailSheet({ open, onClose, detail }: { open: boolean; onClose: () => void; detail: AdDetailData | undefined }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number | null | undefined) => (n === null || n === undefined ? null : formatNumber(n, i18n.language))
  const cur = detail?.budget.currency ?? ''
  const max = Math.max(1, ...(detail?.daily.map((d) => d.spend ?? 0) ?? [0]))

  return (
    <DetailSheet open={open} onClose={onClose} testId="ad-detail-sheet" title={detail?.name ?? '—'} subtitle={detail?.campaign.name}>
      {detail && (
        <div className="space-y-3">
          <MetricStrip testId="ad-budget" items={[
            { key: 'daily', label: t('adAnalysis.budget.daily'), value: fmt(detail.budget.daily) && `${fmt(detail.budget.daily)} ${cur}` },
            { key: 'lifetime', label: t('adAnalysis.budget.lifetime'), value: fmt(detail.budget.lifetime) && `${fmt(detail.budget.lifetime)} ${cur}` },
            { key: 'spent', label: t('adAnalysis.budget.spent'), value: fmt(detail.budget.spent_to_date) && `${fmt(detail.budget.spent_to_date)} ${cur}` },
            { key: 'remaining', label: t('adAnalysis.budget.remaining'), value: fmt(detail.budget.remaining) && `${fmt(detail.budget.remaining)} ${cur}` },
          ]} />
          <MetricStrip testId="ad-schedule" items={[
            { key: 'start', label: t('adAnalysis.schedule.start'), value: detail.schedule.starts_at ? formatDate(detail.schedule.starts_at, i18n.language) : null },
            { key: 'end', label: t('adAnalysis.schedule.end'), value: detail.schedule.ends_at ? formatDate(detail.schedule.ends_at, i18n.language) : null },
          ]} />
          <div className="flex h-16 items-end gap-0.5" role="img" aria-label={t('adAnalysis.dailySpend')} data-testid="ad-daily">
            {detail.daily.length === 0 ? <span className="text-[var(--color-ink-muted)]">—</span> : detail.daily.map((d) => (
              <span key={d.date} title={`${d.date} · ${fmt(d.spend) ?? '—'}`} className="min-w-0 flex-1 rounded-t bg-[var(--brand)]" style={{ height: `${Math.max(4, ((d.spend ?? 0) / max) * 100)}%` }} />
            ))}
          </div>
          <CompactList testId="ad-availability" label={t('adAnalysis.availabilityTitle')}>
            {SHOWN.map((m) => {
              const a = detail.availability[m]

              return <CompactRow key={m} testId="ad-availability-row" tone={a.state === 'not_provided' ? 'neutral' : 'warn'} mark={t(`adAnalysis.metricState.${a.state}`)} title={t(`adAnalysis.metric.${m}`)} subtitle={t(`adAnalysis.metricState.${a.state}`)} figure="" />
            })}
          </CompactList>
        </div>
      )}
    </DetailSheet>
  )
}
