import { useTranslation } from 'react-i18next'
import { RankedRingBoard, type RankedRow } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { OTHER, SERIES } from '@/components/charts/palette'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import type { CampaignQualityRow } from '@/types/api'

/**
 * Which campaigns bring buyers, on the shared ring + ranked board.
 *
 * Spend, revenue and cost per lead are offered only when at least one
 * campaign carries a value: an absent figure is never drawn as zero.
 */
export function CampaignsBoard({ rows, currency }: { rows: CampaignQualityRow[]; currency: string }) {
  const { t, i18n } = useTranslation()
  const num = (v: number) => formatNumber(v, i18n.language)
  const money = (v: number) => formatMoneyCompact(v, currency, i18n.language)
  const has = (pick: (r: CampaignQualityRow) => number | null) => rows.some((r) => pick(r) != null)

  const metrics = [
    { key: 'qualified', label: t('campaignQuality.qualified'), format: num },
    { key: 'leads', label: t('campaignQuality.leads'), format: num },
    { key: 'won', label: t('campaignQuality.won'), format: num },
    ...(has((r) => r.spend) ? [{ key: 'spend', label: t('qualityReport.col.spend'), format: money }] : []),
    ...(has((r) => r.revenue) ? [{ key: 'revenue', label: t('qualityReport.col.revenue'), format: money }] : []),
    { key: 'qualification_rate', label: t('campaignQuality.qualificationRate'), format: (v: number) => `${num(v)}%`, additive: false },
  ]

  const board = rows.map((r, i): RankedRow => ({
    key: `${r.platform}-${r.campaign}`,
    label: r.campaign,
    color: r.platform ? platformColor(r.platform) : (SERIES[i] ?? OTHER),
    values: {
      leads: r.leads,
      qualified: r.qualified,
      won: r.won,
      spend: r.spend ?? undefined,
      revenue: r.revenue ?? undefined,
      qualification_rate: r.qualification_rate,
    },
  }))

  return <RankedRingBoard testId="campaigns-board" initialMetric="qualified" rows={board} metrics={metrics} />
}
