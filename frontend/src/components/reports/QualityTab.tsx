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

type Level = 'source' | 'platform' | 'campaign' | 'ad_set' | 'ad' | 'creative'

interface Row {
  key: string
  label: string
  platform: string | null
  spend: number | null
  leads: number
  valid: number
  contactable: number
  engaged: number
  qualified: number
  appointments: number
  won: number
  revenue: number
  cpl: number | null
  cpql: number | null
  cac: number | null
  roas: number | null
  qualified_rate: number | null
  valid_rate: number | null
  contactable_rate: number | null
  engaged_rate: number | null
  appointment_rate: number | null
  won_rate: number | null
  revenue_per_lead: number | null
  /** One number to rank by, 0–100. */
  index: number | null
}

const STAGES = ['leads', 'valid', 'engaged', 'qualified', 'appointments', 'won'] as const

/** Every figure of the old table now rides the board's chips; costs, rates and returns never feed the ring. */
const COUNTS = ['leads', 'valid', 'contactable', 'engaged', 'qualified', 'appointments', 'won'] as const
const MONEY_SUM = ['spend', 'revenue'] as const
const AVERAGES = ['revenue_per_lead', 'cpl', 'cpql', 'cac', 'roas', 'qualified_rate'] as const
const METRIC_KEYS = [...COUNTS, ...MONEY_SUM, ...AVERAGES] as const

/** The funnel as shares of the leads that arrived: each is a column of the ranking. */
const RATES = ['valid_rate', 'contactable_rate', 'engaged_rate', 'qualified_rate', 'appointment_rate', 'won_rate'] as const

/**
 * Platform → campaign → ad set → ad → creative: the whole chain at one level.
 *
 * The picture first — how many survived each step, and who brought the most
 * real customers — then the table, for the figures. Every level adds up to the
 * same totals, so drilling down never changes the story.
 */
export function QualityTab({ dateFrom, dateTo }: { dateFrom?: string; dateTo?: string }) {
  const { t, i18n } = useTranslation()
  const [level, setLevel] = useState<Level>('platform')

  const { data } = useQuery({
    queryKey: ['quality-report', level, dateFrom, dateTo],
    queryFn: () => apiGet<{ rows: Row[]; currency: string }>('/reports/quality', { level, date_from: dateFrom, date_to: dateTo, days: dateFrom ? undefined : 30 }),
  })

  const before = beforeOf(dateFrom, dateTo)
  const earlier = useQuery({
    queryKey: ['quality-report-before', level, before],
    queryFn: () => apiGet<{ rows: Row[]; currency: string }>('/reports/quality', { level, date_from: before?.from, date_to: before?.to }),
    enabled: before !== null,
  })

  const money = (v: number | null) => formatMoneyCompact(v, data?.currency ?? 'SAR', i18n.language)
  const label = (r: Row) => (level === 'platform' || level === 'source' ? t(`platforms.${r.key}`, { defaultValue: r.key }) : r.label)
  const sum = (k: keyof Row, rows: Row[] | undefined = data?.rows): number | null => (rows ? rows.reduce((a, r) => a + (Number(r[k]) || 0), 0) : null)
  /** A cost is worked out from the period's own totals (spend over its leads), never averaged from the rows. */
  const ratio = (top: keyof Row, bottom: keyof Row, rows: Row[] | undefined): number | null => {
    const a = sum(top, rows)
    const b = sum(bottom, rows)

    return a !== null && b !== null && b > 0 && a > 0 ? a / b : null
  }

  /** What reaching a stage cost on average; absent when nothing was spent or nobody reached it. */
  const spendPer = (k: (typeof STAGES)[number]) => {
    const v = ratio('spend', k, data?.rows)

    return v === null ? null : money(v)
  }

  const metrics: RankedMetric[] = METRIC_KEYS.map((k): RankedMetric => {
    const additive = !(AVERAGES as readonly string[]).includes(k)
    const format = k === 'roas' ? (v: number) => `${v}x`
      : k === 'qualified_rate' ? (v: number) => `${formatNumber(v, i18n.language)}%`
      : (MONEY_SUM as readonly string[]).includes(k) || ['revenue_per_lead', 'cpl', 'cpql', 'cac'].includes(k) ? (v: number) => money(v)
      : (v: number) => formatNumber(v, i18n.language)

    return { key: k, label: t(`qualityReport.col.${k === 'qualified_rate' ? 'qualified' : k}`) + (k === 'qualified_rate' ? ' %' : ''), format, additive }
  })

  return (
    <div className="space-y-3" data-testid="quality-report">
      <Tabs
        testId="quality-level"
        value={level}
        onChange={setLevel}
        items={(['source', 'platform', 'campaign', 'ad_set', 'ad', 'creative'] as const).map((k) => ({ key: k, label: t(`qualityReport.level.${k}`) }))}
      />

      {!data ? (
        <Skeleton className="h-72" />
      ) : (
        <>
          <div className="grid gap-3 lg:grid-cols-12">
            <Card className="lg:col-span-5">
              <CardBody>
                <FunnelBoard testId="quality-funnel" stages={STAGES.map((k) => ({ key: k, label: t(`campaigns.stage.${k}`), count: sum(k), cost: spendPer(k) }))} />
              </CardBody>
            </Card>
            <Card className="lg:col-span-7">
              <CardBody>
                <h2 className="t-card-title mb-3">{t('qualityReport.realCustomers')}</h2>
                <RankedRingBoard
                  testId="quality-board"
                  initialMetric="qualified"
                  rows={data.rows.map((r, i): RankedRow => ({
                    key: r.key,
                    label: label(r),
                    color: r.platform ? platformColor(r.platform) : (SERIES[i] ?? OTHER),
                    values: Object.fromEntries(METRIC_KEYS.map((k) => [k, r[k]])),
                  }))}
                  metrics={metrics}
                />
              </CardBody>
            </Card>
          </div>

          <QualityRanking rows={data.rows} label={label} money={money} />

          {before && (
            <Card data-testid="quality-trends"><CardBody>
              <h2 className="t-card-title mb-3">{t('boards.compare')}</h2>
              <TrendsBoard testId="quality-trends-board" currentLabel={rangeLabel(dateFrom, dateTo)} previousLabel={rangeLabel(before.from, before.to)}
                rows={[
                  ...STAGES.map((k) => ({ key: k, label: t(`campaigns.stage.${k}`), current: sum(k), previous: sum(k, earlier.data?.rows), format: (v: number) => formatNumber(v, i18n.language) })),
                  { key: 'revenue', label: t('qualityReport.col.revenue'), current: sum('revenue'), previous: sum('revenue', earlier.data?.rows), format: (v: number) => money(v) },
                  { key: 'cpl', label: t('qualityReport.col.cpl'), current: ratio('spend', 'leads', data.rows), previous: ratio('spend', 'leads', earlier.data?.rows), format: (v: number) => money(v), invert: true },
                  { key: 'cpql', label: t('qualityReport.col.cpql'), current: ratio('spend', 'qualified', data.rows), previous: ratio('spend', 'qualified', earlier.data?.rows), format: (v: number) => money(v), invert: true },
                ]} />
            </CardBody></Card>
          )}
        </>
      )}
    </div>
  )
}

/**
 * Who brings the best leads, best first: a bar for the index, and under it the
 * shape of the funnel — what share were valid, reachable, engaged, qualified,
 * booked and won — as a row of cells shaded by how high each is.
 */
function QualityRanking({ rows, label, money }: { rows: Row[]; label: (r: Row) => string; money: (v: number | null) => string }) {
  const { t } = useTranslation()
  const ranked = rows.filter((r) => r.index !== null && r.leads > 0).sort((a, b) => (b.index ?? 0) - (a.index ?? 0)).slice(0, 8)

  if (ranked.length === 0) return null

  return (
    <Card data-testid="quality-ranking">
      <CardBody>
        <h2 className="t-card-title mb-3">{t('qualityReport.ranking')}</h2>
        <ol className="space-y-3">
          {ranked.map((r, i) => (
            <li key={r.key} data-testid="quality-rank" className="grid gap-1.5">
              <div className="flex items-center gap-3">
                <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--color-surface-sunken)] text-[0.875rem] font-bold tabular-nums">{i + 1}</span>
                <span className="min-w-0 flex-1 truncate text-[1rem] font-semibold" dir="auto">{label(r)}</span>
                <span className="text-[0.875rem] tabular-nums text-[var(--color-ink-muted)]" dir="ltr">
                  {t('qualityReport.perLead')} {money(r.revenue_per_lead)} · {t('qualityReport.col.cpql')} {money(r.cpql)}
                </span>
                <span className="w-9 text-end text-[1.125rem] font-bold tabular-nums" data-testid="quality-index">{r.index}</span>
              </div>
              <div className="h-2 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]">
                <div className="h-full rounded-full bg-[var(--brand)]" style={{ width: `${Math.min(100, r.index ?? 0)}%` }} />
              </div>
              <div className="grid grid-cols-3 gap-1 sm:grid-cols-6">
                {RATES.map((key) => {
                  const value = r[key]

                  return (
                    <span
                      key={key}
                      data-rate={key}
                      className="rounded-md px-1.5 py-1 text-center text-[0.8125rem] font-semibold tabular-nums"
                      style={{ background: `color-mix(in srgb, var(--brand) ${Math.round(Math.min(100, (value ?? 0)) * 0.6)}%, var(--color-surface-sunken))` }}
                      title={t(`qualityReport.rate.${key}`)}
                    >
                      <span className="block text-[0.75rem] font-medium opacity-80">{t(`qualityReport.rate.${key}`)}</span>
                      {value === null ? '—' : `${value}%`}
                    </span>
                  )
                })}
              </div>
            </li>
          ))}
        </ol>
      </CardBody>
    </Card>
  )
}
