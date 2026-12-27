import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, DecisionCard, MetricStrip, PageHeader, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { KpiHint } from '@/components/insights/KpiHint'
import { AdChain } from '@/components/campaigns/ad/AdChain'
import { AdPreview } from '@/components/campaigns/ad/AdPreview'
import { AdDetailSheet } from '@/components/campaigns/ad/AdDetailSheet'
import { AdAttribution } from '@/components/campaigns/ad/AdAttribution'
import { AdQuality } from '@/components/campaigns/ad/AdQuality'
import { AdBreakdown } from '@/components/campaigns/ad/AdBreakdown'
import { AdKpiStrip } from '@/components/campaigns/ad/AdKpiStrip'
import { useAdAttribution, useAdDetail, useAdHierarchy, useAdKpis } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

const DAYS = ['7', '30', '90']
const isoDay = (d: Date) => d.toISOString().slice(0, 10)

/**
 * One ad, by the platform's own id: its figures, the chain it sits in and what its registrations were. The platform's own
 * lead claim stands beside the leads we received, never merged. Everything absent is a dash with its reason.
 */
export function AdAnalysisPage() {
  const { t, i18n } = useTranslation()
  const { source = '', adId = '' } = useParams()
  const [days, setDays] = useState('30')
  const [sheet, setSheet] = useState(false)
  const [compare, setCompare] = useState(false)
  const detail = useAdDetail(source, adId)
  const to = new Date()
  const from = new Date(to.getTime() - (Number(days) - 1) * 86_400_000)
  const kpis = useAdKpis('ad', isoDay(from), isoDay(to), undefined, true)
  const attribution = useAdAttribution(source, adId, isoDay(from), isoDay(to))
  // The window just before, in the same length; asked for only when the comparison is on.
  const span = Number(days) * 86_400_000
  const before = useAdKpis('ad', isoDay(new Date(from.getTime() - span)), isoDay(new Date(from.getTime() - 86_400_000)), undefined, false, compare)
  const row = kpis.data?.find((r) => r.external_id === adId)
  const self = useAdHierarchy('ad', { source, ad: adId })
  const mine = self.data?.find((r) => r.id === adId)
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const platform = row?.kpis.platform_leads?.value ?? null
  const ours = row?.kpis.leads?.value ?? mine?.leads ?? null

  return (
    <div className="min-w-0 space-y-3" data-testid="ad-analysis">
      <PageHeader
        title={row?.name ?? mine?.name ?? adId}
        subtitle={t('adAnalysis.subtitle', { source: t(`platforms.${source}`, { defaultValue: source }) })}
        filters={<div className="flex min-w-0 flex-wrap gap-2"><OptionChips label={t('adAnalysis.period')} testId="ad-period" value={days} onChange={(k) => k && setDays(k)} options={DAYS.map((d) => ({ key: d, label: t('adAnalysis.days', { count: Number(d) }) }))} /><OptionChips label={t('adAnalysis.compare')} testId="ad-compare" value={compare ? 'on' : 'off'} onChange={(k) => k && setCompare(k === 'on')} options={[{ key: 'off', label: t('adAnalysis.compareOff') }, { key: 'on', label: t('adAnalysis.compareOn') }]} /></div>}
      />
      <AdPreview detail={detail.data} onOpen={() => setSheet(true)} />
      <AdDetailSheet open={sheet} onClose={() => setSheet(false)} detail={detail.data} />
      {kpis.isLoading ? <Skeleton className="h-16" /> : <AdKpiStrip row={row} from={isoDay(from)} to={isoDay(to)} previous={compare && !before.isLoading ? { row: before.data?.find((r) => r.external_id === adId) } : undefined} />}

      <DecisionCard
        testId="ad-claim"
        title={t('adAnalysis.claimTitle')}
        what={<span className="inline-flex items-center gap-1.5" dir="ltr">{platform === null ? '—' : fmt(platform)} <span className="text-[var(--color-ink-muted)]">→</span> {ours === null ? '—' : fmt(ours)} <KpiHint rule="ad_leads" /></span>}
        why={t('adAnalysis.claimWhy')}
        action={mine ? { label: t('adAnalysis.openLeads'), href: mine.href } : undefined}
      />

      <AdQuality source={source} adId={adId} from={isoDay(from)} to={isoDay(to)} />

      <AdAttribution data={attribution.data} />

      <AdBreakdown breakdown={row?.breakdown} lost={row?.kpis.lost?.value ?? null} />

      <Card><CardBody className="p-0"><AdChain source={source} adId={adId} /></CardBody></Card>

      {mine && <MetricStrip testId="ad-registrations" items={[
        { key: 'registrations', label: t('adAnalysis.registrations'), value: mine.registrations === null ? null : fmt(mine.registrations), href: mine.href },
        { key: 'duplicates', label: t('adAnalysis.duplicates'), value: mine.duplicates === null ? null : fmt(mine.duplicates) },
      ]} />}
    </div>
  )
}
