import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, Skeleton, Tabs } from '@/components/ui'
import { FunnelBoard, RankedRingBoard, TrendsBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { beforeOf, rangeLabel } from './boardKit'
import { platformColor } from '@/components/charts'
import { OTHER, SERIES } from '@/components/charts/palette'
import { apiGet } from '@/lib/api'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import type { CampaignTotals } from '@/features/campaigns'

type Group = 'platform' | 'project' | 'company'

const STAGES = ['leads', 'valid', 'engaged', 'qualified', 'appointments', 'won'] as const

interface Data {
  group: Group
  rows: (CampaignTotals & { key: string; name: string | null })[]
  totals: CampaignTotals
  currency: string
  attribution?: { synced_campaigns: number; campaign_basis_available: boolean }
  source_attribution?: {
    basis: 'lead_source'
    rows: { source: string; leads: number; qualified: number; interested: number; visit: number; reservation: number; won: number; revenue: number }[]
    totals: Record<'leads' | 'qualified' | 'interested' | 'visit' | 'reservation' | 'won' | 'revenue', number>
  }
}

/**
 * Marketing and sales on one page: what was spent, and what it became.
 *
 * Grouped the way the business is organised — platform, project, company — and
 * every group is the sum of its campaigns, so the holding's number and the
 * campaign's number can never disagree. Each group is a card: spend, leads,
 * how many were real, what a real one cost, and the return.
 */
export function MarketingSalesTab({ dateFrom, dateTo }: { dateFrom?: string; dateTo?: string }) {
  const { t, i18n } = useTranslation()
  const [group, setGroup] = useState<Group>('platform')

  const { data } = useQuery({
    queryKey: ['marketing-sales', group, dateFrom, dateTo],
    queryFn: () => apiGet<Data>('/reports/marketing-sales', { group, date_from: dateFrom, date_to: dateTo, days: dateFrom ? undefined : 30 }),
  })

  const before = beforeOf(dateFrom, dateTo)
  const earlier = useQuery({
    queryKey: ['marketing-sales-before', group, before],
    queryFn: () => apiGet<Data>('/reports/marketing-sales', { group, date_from: before?.from, date_to: before?.to }),
    enabled: before !== null,
  })

  const money = (v: number | null) => formatMoneyCompact(v, data?.currency ?? 'SAR', i18n.language)
  const label = (row: Data['rows'][number]) =>
    group === 'platform' ? t(`platforms.${row.key}`, { defaultValue: row.key }) : row.name ?? t('marketingSales.unassigned')

  /** What reaching a stage cost: the period's spend over its count; absent when nothing was spent or nobody got there. */
  const perStage = (key: (typeof STAGES)[number]) => {
    const spend = data?.totals.spend
    const count = data?.totals[key]

    return typeof spend === 'number' && spend > 0 && typeof count === 'number' && count > 0 ? money(spend / count) : null
  }

  const metrics: RankedMetric[] = [
    ...(['leads', 'qualified', 'won'] as const).map((k): RankedMetric => ({ key: k, label: t(`campaigns.stage.${k}`), format: (v) => formatNumber(v, i18n.language) })),
    { key: 'spend', label: t('campaigns.figure.spend'), format: (v) => money(v) },
    { key: 'cpl', label: t('campaigns.figure.cpl'), format: (v) => money(v), additive: false },
    { key: 'cpql', label: t('campaigns.figure.cpql'), format: (v) => money(v), additive: false },
    { key: 'roas', label: t('campaigns.figure.roas'), format: (v) => `${v}x`, additive: false },
    { key: 'qualified_rate', label: t('qualityReport.rate.qualified_rate'), format: (v) => `${formatNumber(v, i18n.language)}%`, additive: false },
  ]

  return (
    <div className="space-y-3" data-testid="marketing-sales">
      <Tabs
        testId="marketing-group"
        value={group}
        onChange={setGroup}
        items={(['platform', 'project', 'company'] as const).map((key) => ({ key, label: t(`marketingSales.by.${key}`) }))}
      />

      {!data ? (
        <Skeleton className="h-64" />
      ) : (
        <>
          {/*
            Two attributions, each named. By source: every lead by the platform it came from — what any workspace has.
            By synced campaign: needs connected ad accounts. Without them, the campaign figures are not zeros; they are absent.
          */}
          {data.source_attribution && (
            <Card data-testid="source-attribution">
              <CardBody>
                <h2 className="t-card-title mb-3">{t('marketingSales.sourceTitle')}</h2>
                {data.source_attribution.rows.length === 0 ? (
                  <p className="t-caption">{t('marketingSales.noLeads')}</p>
                ) : (
                  <RankedRingBoard
                    testId="source-board"
                    initialMetric="leads"
                    rows={data.source_attribution.rows.map((row, i): RankedRow => ({
                      key: row.source,
                      label: row.source === 'unknown' ? t('marketingSales.unknownSource') : t(`platforms.${row.source}`, { defaultValue: row.source }),
                      color: row.source === 'unknown' ? OTHER : platformColor(row.source) ?? SERIES[i] ?? OTHER,
                      values: { leads: row.leads, qualified: row.qualified, interested: row.interested, visit: row.visit, reservation: row.reservation, won: row.won, revenue: row.revenue },
                    }))}
                    metrics={[
                      ...(['leads', 'qualified', 'interested', 'visit', 'won'] as const).map((k): RankedMetric => ({ key: k, label: t(`manager.reFunnel.${k}`), format: (v) => formatNumber(v, i18n.language) })),
                      { key: 'revenue', label: t('qualityReport.col.revenue'), format: (v) => money(v) },
                    ]}
                  />
                )}
              </CardBody>
            </Card>
          )}

          <h2 className="t-card-title pt-2" data-testid="campaign-attribution-title">{t('marketingSales.campaignTitle')}</h2>
          {data.attribution && !data.attribution.campaign_basis_available ? (
            <Card data-testid="no-synced-campaigns"><CardBody><p className="text-[0.9375rem]">{t('marketingSales.noSyncedCampaigns')}</p></CardBody></Card>
          ) : (
          <>
          <div className="grid gap-3 lg:grid-cols-12">
            <Card className="lg:col-span-5">
              <CardBody>
                <FunnelBoard testId="marketing-funnel" stages={STAGES.map((key) => ({ key, label: t(`campaigns.stage.${key}`), count: data.totals[key], cost: perStage(key) }))} />
              </CardBody>
            </Card>
            <Card className="lg:col-span-7">
              <CardBody>
                <h2 className="t-card-title mb-3">{t('marketingSales.qualifiedBy')}</h2>
                <RankedRingBoard
                  testId="marketing-board"
                  initialMetric="qualified"
                  rows={data.rows.map((row, i): RankedRow => ({
                    key: row.key,
                    label: label(row),
                    color: group === 'platform' ? platformColor(row.key) : SERIES[i] ?? OTHER,
                    values: { spend: row.spend, leads: row.leads, qualified: row.qualified, won: row.won, cpl: row.cpl, cpql: row.cpql, roas: row.roas, qualified_rate: row.qualified_rate },
                  }))}
                  metrics={metrics}
                />
              </CardBody>
            </Card>
          </div>

          {before && (
            <Card data-testid="marketing-trends"><CardBody>
              <h2 className="t-card-title mb-3">{t('boards.compare')}</h2>
              <TrendsBoard testId="marketing-trends-board" currentLabel={rangeLabel(dateFrom, dateTo)} previousLabel={rangeLabel(before.from, before.to)}
                rows={[
                  ...STAGES.map((k) => ({ key: k, label: t(`campaigns.stage.${k}`), current: data.totals[k], previous: earlier.data?.totals[k], format: (v: number) => formatNumber(v, i18n.language) })),
                  { key: 'spend', label: t('campaigns.figure.spend'), current: data.totals.spend, previous: earlier.data?.totals.spend, format: (v: number) => money(v) },
                  { key: 'cpl', label: t('campaigns.figure.cpl'), current: data.totals.cpl, previous: earlier.data?.totals.cpl, format: (v: number) => money(v), invert: true },
                  { key: 'cpql', label: t('campaigns.figure.cpql'), current: data.totals.cpql, previous: earlier.data?.totals.cpql, format: (v: number) => money(v), invert: true },
                  { key: 'roas', label: t('campaigns.figure.roas'), current: data.totals.roas, previous: earlier.data?.totals.roas, format: (v: number) => `${v}x` },
                ]} />
            </CardBody></Card>
          )}
          </>
          )}
        </>
      )}
    </div>
  )
}
