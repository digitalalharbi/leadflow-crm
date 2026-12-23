import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { FunnelBoard, Hint, RankedRingBoard, TrendsBoard, isNum, type RankedMetric, type RankedRow, type TrendRow } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { OTHER, SERIES } from '@/components/charts/palette'
import type { ChainFigures, ChainRow } from '@/features/reportShares'
import { formatNumber } from '@/lib/format'
import type { Ctx } from './ReportSections'

/** The stages of the chain, in the order a lead walks them. A stage a report does not carry is left out, never drawn as zero. */
const STAGES = ['leads', 'valid', 'engaged', 'qualified', 'appointments', 'won'] as const

const COUNTS = ['leads', 'valid', 'contactable', 'engaged', 'qualified', 'interested', 'visits', 'reservations', 'appointments', 'won'] as const
const MONEY = ['spend', 'revenue', 'revenue_per_lead', 'cpl', 'cpql', 'cac'] as const
/** Shares of the leads that arrived (each from its own base) and the one ranking number. Never added up by the ring. */
const RATES = ['qualified_rate', 'won_rate', 'valid_rate', 'contactable_rate', 'engaged_rate', 'appointment_rate'] as const
const LOWER_IS_BETTER = ['spend', 'cpl', 'cpql', 'cac']

type Key = (typeof COUNTS)[number] | (typeof MONEY)[number] | (typeof RATES)[number] | 'roas' | 'index'

function labelOf(key: Key, t: (k: string) => string): string {
  if (key === 'index') return t('qualityReport.col.index')
  if ((RATES as readonly string[]).includes(key)) return t(`qualityReport.rate.${key}`)
  if (key === 'interested' || key === 'visits' || key === 'reservations') return t(`share.metric.${key}`)
  if (key === 'spend' || key === 'revenue' || key === 'revenue_per_lead' || key === 'cpl' || key === 'cpql' || key === 'cac' || key === 'roas' || key === 'valid' || key === 'contactable' || key === 'engaged' || key === 'appointments') return t(`qualityReport.col.${key}`)

  return t(`campaigns.stage.${key}`)
}

/**
 * The chain's figures as the board's chips. Only the ones some row carries are offered: what the server withheld (money for
 * somebody who may not see it, figures an owner switched off) is not in the data, so it is not a chip either.
 */
function chainMetrics(rows: ChainRow[], keys: readonly Key[], ctx: Ctx, initial: Key[], t: (k: string) => string, lang: string): RankedMetric[] {
  const has = (k: Key) => rows.some((r) => k in r)

  return keys.filter(has).map((key): RankedMetric => {
    const additive = (COUNTS as readonly string[]).includes(key) || key === 'spend' || key === 'revenue'
    const format = (RATES as readonly string[]).includes(key) ? (v: number) => `${formatNumber(v, lang)}%`
      : key === 'roas' ? (v: number) => `${v}x`
      : (MONEY as readonly string[]).includes(key) ? (v: number) => ctx.money(v)
      : (v: number) => formatNumber(v, lang)

    return { key, label: labelOf(key, t), format, additive }
  }).toSorted((a, b) => Number(initial.includes(b.key as Key)) - Number(initial.includes(a.key as Key)))
}

function rankedRows(rows: ChainRow[], keys: readonly Key[], color: (r: ChainRow, i: number) => string, label: (r: ChainRow) => string): RankedRow[] {
  return rows.map((r, i): RankedRow => ({
    key: r.key,
    label: label(r),
    color: color(r, i),
    values: Object.fromEntries(keys.map((k) => [k, (r as unknown as Record<string, number | null | undefined>)[k] ?? null])),
  }))
}

function stagesOf(totals: ChainFigures, ctx: Ctx) {
  const cost = totals.cost_per_stage

  return STAGES.filter((k) => k in totals).map((k) => ({
    key: k,
    label: k,
    count: totals[k] ?? null,
    cost: cost && isNum(cost[k]) ? ctx.money(cost[k]) : null,
  }))
}

function trendRows(now: ChainFigures, before: ChainFigures, ctx: Ctx, labelFor: (k: Key) => string, lang: string): TrendRow[] {
  const keys: Key[] = [...STAGES.filter((k) => k in now), ...(['spend', 'revenue', 'cpl', 'cpql', 'roas'] as const).filter((k) => k in now)]
  const cur = now as unknown as Record<string, number | null | undefined>
  const prev = before as unknown as Record<string, number | null | undefined>

  return keys.map((k) => ({
    key: k,
    label: labelFor(k),
    current: cur[k] ?? null,
    previous: prev[k] ?? null,
    format: k === 'roas' ? (v: number) => `${v}x` : (MONEY as readonly string[]).includes(k) ? (v: number) => ctx.money(v) : (v: number) => formatNumber(v, lang),
    invert: LOWER_IS_BETTER.includes(k),
  }))
}

const periodLabel = (r?: { from: string; to: string }) => (r ? `${r.from} → ${r.to}` : '—')

/**
 * Lead quality along the whole chain at one level, on the shared boards: the funnel with what each stage cost, the ring and
 * ranked list that switch between every figure, and this period against the one before. Drawn by the analytics tab, a live
 * link and a saved report from one payload, so a figure is the same in all three.
 */
export function QualitySection({ ctx }: { ctx: Ctx }) {
  const { t, i18n } = useTranslation()
  const d = ctx.data.quality

  if (!d || d.rows.length === 0) return null

  const byPlatform = d.level === 'source' || d.level === 'platform'
  const label = (r: ChainRow) => (byPlatform ? t(`platforms.${r.key}`, { defaultValue: r.key }) : (r.label ?? r.key))
  const color = (r: ChainRow, i: number) => (byPlatform ? platformColor(r.key) : r.platform ? platformColor(r.platform) : (SERIES[i] ?? OTHER))
  const all: Key[] = [...COUNTS, ...MONEY, 'roas', ...RATES, 'index']
  const metrics = chainMetrics(d.rows, all, ctx, ['qualified'], (k) => t(k), i18n.language)
  const keys = metrics.map((m) => m.key as Key)
  const stages = stagesOf(d.totals, ctx).map((s) => ({ ...s, label: t(`campaigns.stage.${s.key}`) }))
  const compare = d.previous_totals && ctx.data.report.previous ? trendRows(d.totals, d.previous_totals, ctx, (k) => labelOf(k, (x) => t(x)), i18n.language) : null

  return (
    <div className="space-y-3" data-testid="quality-report">
      <div className="grid gap-3 lg:grid-cols-12">
        <Card className="lg:col-span-5"><CardBody>
          <FunnelBoard testId="quality-funnel" stages={stages} />
        </CardBody></Card>
        <Card className="lg:col-span-7"><CardBody>
          <h2 className="t-card-title mb-3">{t('qualityReport.realCustomers')}</h2>
          <RankedRingBoard testId="quality-board" initialMetric={keys.includes('qualified') ? 'qualified' : keys[0]} rows={rankedRows(d.rows, keys, color, label)} metrics={metrics} />
        </CardBody></Card>
      </div>
      {compare && compare.length > 0 && (
        <Card data-testid="quality-trends"><CardBody>
          <h2 className="t-card-title mb-3">{t('boards.compare')}</h2>
          <TrendsBoard testId="quality-trends-board" currentLabel={periodLabel(ctx.data.report)} previousLabel={periodLabel(ctx.data.report.previous)} rows={compare} />
        </CardBody></Card>
      )}
    </div>
  )
}

/**
 * Marketing against sales. Two attributions, each named: every lead by the platform it came from (what any workspace has),
 * and the synced ad campaigns grouped by platform, project or company (which needs connected ad accounts). Without them the
 * campaign figures are absent, never zeros.
 */
export function MarketingSalesSection({ ctx }: { ctx: Ctx }) {
  const { t, i18n } = useTranslation()
  const d = ctx.data.marketing_sales

  if (!d) return null

  const group = d.group
  const label = (r: ChainRow) => (group === 'platform' ? t(`platforms.${r.key}`, { defaultValue: r.key }) : (r.name ?? t('marketingSales.unassigned')))
  const color = (r: ChainRow, i: number) => (group === 'platform' ? platformColor(r.key) : (SERIES[i] ?? OTHER))
  const all: Key[] = ['leads', 'qualified', 'won', 'spend', 'revenue', 'cpl', 'cpql', 'cac', 'roas', 'qualified_rate']
  const metrics = chainMetrics(d.rows, all, ctx, ['qualified'], (k) => t(k), i18n.language)
  const keys = metrics.map((m) => m.key as Key)
  const totals = d.totals
  const stages = totals ? stagesOf(totals, ctx).map((s) => ({ ...s, label: t(`campaigns.stage.${s.key}`) })) : []
  const compare = totals && d.previous_totals && ctx.data.report.previous ? trendRows(totals, d.previous_totals, ctx, (k) => labelOf(k, (x) => t(x)), i18n.language) : null

  const sourceMetrics: RankedMetric[] = [
    ...(['leads', 'qualified', 'interested', 'visit', 'won'] as const).map((k): RankedMetric => ({ key: k, label: t(`manager.reFunnel.${k}`), format: (v) => formatNumber(v, i18n.language) })),
    ...(d.sources.rows.some((r) => 'revenue' in r) ? [{ key: 'revenue', label: t('qualityReport.col.revenue'), format: (v: number) => ctx.money(v) }] : []),
  ]

  return (
    <div className="space-y-3" data-testid="marketing-sales">
      {d.sources.rows.length > 0 && (
        <Card data-testid="source-attribution"><CardBody>
          <h2 className="t-card-title mb-3 flex items-center gap-1">{t('marketingSales.sourceTitle')}<Hint text={t('marketingSales.sourceHint')} /></h2>
          <RankedRingBoard
            testId="source-board"
            initialMetric="leads"
            rows={d.sources.rows.map((r, i): RankedRow => ({
              key: r.source,
              label: r.source === 'unknown' ? t('marketingSales.unknownSource') : t(`platforms.${r.source}`, { defaultValue: r.source }),
              color: r.source === 'unknown' ? OTHER : (platformColor(r.source) ?? SERIES[i] ?? OTHER),
              values: { leads: r.leads, qualified: r.qualified, interested: r.interested, visit: r.visit, won: r.won, ...(r.revenue !== undefined ? { revenue: r.revenue } : {}) },
            }))}
            metrics={sourceMetrics}
          />
        </CardBody></Card>
      )}

      <h2 className="t-card-title flex items-center gap-1 pt-1" data-testid="campaign-attribution-title">
        {t('marketingSales.campaignTitle')}
        {d.basis.by_person && <Hint text={t('marketingSales.byPerson')} />}
      </h2>

      {!d.basis.by_person && !d.basis.campaign_basis_available && (
        <Card data-testid="no-synced-campaigns"><CardBody><p className="text-[0.9375rem]">{t('marketingSales.noSyncedCampaigns')}</p></CardBody></Card>
      )}

      {d.basis.campaign_basis_available && totals && (
        <>
          <div className="grid gap-3 lg:grid-cols-12">
            <Card className="lg:col-span-5"><CardBody>
              <FunnelBoard testId="marketing-funnel" stages={stages} />
            </CardBody></Card>
            <Card className="lg:col-span-7"><CardBody>
              <h2 className="t-card-title mb-3">{t('marketingSales.qualifiedBy')}</h2>
              <RankedRingBoard testId="marketing-board" initialMetric={keys.includes('qualified') ? 'qualified' : keys[0]} rows={rankedRows(d.rows, keys, color, label)} metrics={metrics} />
            </CardBody></Card>
          </div>
          {compare && compare.length > 0 && (
            <Card data-testid="marketing-trends"><CardBody>
              <h2 className="t-card-title mb-3">{t('boards.compare')}</h2>
              <TrendsBoard testId="marketing-trends-board" currentLabel={periodLabel(ctx.data.report)} previousLabel={periodLabel(ctx.data.report.previous)} rows={compare} />
            </CardBody></Card>
          )}
        </>
      )}
    </div>
  )
}
