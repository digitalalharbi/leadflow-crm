import { useTranslation } from 'react-i18next'
import { MetricStrip, type MetricItem } from '@/components/ui'
import { ChangePill } from '@/components/boards'
import { pctChange } from '@/components/boards/boardMath'
import { useKpis } from '@/features/kpis'
import type { AdKpiRow } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

const ORDER = ['spend', 'impressions', 'clicks', 'ctr', 'cpc', 'cpm', 'platform_leads', 'leads', 'qualified', 'cpl', 'cost_per_qualified', 'reach', 'frequency', 'video_views', 'video_completion'] as const
const PERCENT = new Set(['ctr'])
/** Lower is better. */
const COST = new Set(['cpc', 'cpm', 'cpl', 'cost_per_qualified'])

/**
 * The ad's figures from the one registry. A figure with no value is a dash and its tooltip says why (no spend rows, no
 * denominator, two currencies); the tooltip also carries the definition and the period. Never a zero for "not known".
 */
export function AdKpiStrip({ row, from, to, previous }: { row: AdKpiRow | undefined; from: string; to: string; previous?: { row: AdKpiRow | undefined } }) {
  const { t, i18n } = useTranslation()
  const defs = useKpis()
  const fmt = (n: number) => formatNumber(n, i18n.language)

  const items: MetricItem[] = ORDER.map((key) => {
    const cell = row?.kpis[key]
    const def = defs[`ad_${key}`]
    const label = def?.label ?? t(`adAnalysis.kpi.${key}`)
    const why = cell && cell.value === null && cell.reason ? ` — ${t(`adAnalysis.reason.${cell.reason}`)}` : ''
    const value = cell?.value === null || cell === undefined ? null : `${fmt(cell.value)}${PERCENT.has(key) ? '٪' : ''}${cell.currency && ['spend', 'cpc', 'cpm', 'cpl', 'cost_per_qualified'].includes(key) ? ` ${cell.currency}` : ''}`

    // The change comes from the raw values of both periods; with the comparison off there is no `previous` and no pill, and an absent value is no change, not a zero.
    const extra = previous ? <ChangePill change={pctChange(cell?.value, previous.row?.kpis[key]?.value)} invert={COST.has(key)} /> : undefined

    return { key, label, value, extra, testId: `ad-kpi-${key}`, valueTestId: `ad-kpi-${key}-value`, hint: `${def?.formula ?? label} · ${from} → ${to}${why}` }
  })

  return <MetricStrip items={items} testId="ad-kpi-strip" />
}
