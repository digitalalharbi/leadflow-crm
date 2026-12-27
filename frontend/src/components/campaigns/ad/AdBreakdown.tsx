import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import type { AdBreakdown as Breakdown } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

/**
 * Why this ad's leads were lost and how their last call ended. A split of the leads the strip already counts:
 * the reasons add up to the "lost" figure, so nothing here is a second number. Nothing to show means nothing is drawn.
 */
export function AdBreakdown({ breakdown, lost }: { breakdown: Breakdown | undefined; lost: number | null }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const reasons = breakdown?.lost_reasons ?? []
  const outcomes = breakdown?.last_outcomes ?? []

  if (reasons.length === 0 && outcomes.length === 0) return null

  return (
    <CompactList testId="ad-breakdown" label={t('adAnalysis.breakdownTitle')}>
      {reasons.map((r) => (
        <CompactRow
          key={`r-${r.key}`}
          testId="ad-lost-reason"
          mark={t('adAnalysis.lostMark')}
          tone="bad"
          title={r.label ?? t(`adAnalysis.lostReason.${r.key}`, { defaultValue: r.key })}
          subtitle={lost ? `${Math.round((r.count / lost) * 100)}%` : null}
          figure={fmt(r.count)}
        />
      ))}
      {outcomes.map((o) => (
        <CompactRow
          key={`o-${o.outcome}`}
          testId="ad-last-outcome"
          mark={t('adAnalysis.callMark')}
          tone="neutral"
          title={t(`adAnalysis.callOutcome.${o.outcome}`, { defaultValue: o.outcome })}
          figure={fmt(o.count)}
        />
      ))}
    </CompactList>
  )
}
