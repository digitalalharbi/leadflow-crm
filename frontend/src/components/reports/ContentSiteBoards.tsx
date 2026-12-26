import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { RankedRingBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import type { Ctx } from './ReportSections'

/**
 * The ads and the site as one ring + ranked board each. The live report, the saved report and the internal tabs all
 * draw through these two, so a figure added here reaches every surface at once. A figure the server left out is not
 * offered; a missing one is a dash, never a zero.
 */
export interface ContentRow { name: string; platform: string | null; leads: number; qualified: number; won: number; ctr?: number | null; fatigue?: number | null; spend?: number | null; cpql?: number | null; previous?: Record<string, number | null> }
export interface SiteRow { name: string; channel: string; clicks: number; visitors: number; leads: number; qualified: number; won: number; previous?: Record<string, number | null> }

const CONTENT_KEYS = ['qualified', 'leads', 'won', 'ctr', 'fatigue', 'spend', 'cpql']
const SITE_KEYS = ['clicks', 'visitors', 'leads', 'qualified', 'won']
/** A rate, a cost or a score is not a part of a whole: it never feeds the ring. */
const NOT_ADDITIVE = ['ctr', 'fatigue', 'cpql']

function metricsOf(rows: Record<string, unknown>[], keys: string[], label: (k: string) => string, fmt: (k: string, v: number) => string): RankedMetric[] {
  return keys.filter((k) => rows.some((r) => r[k] !== undefined)).map((k) => ({ key: k, label: label(k), format: (v: number) => fmt(k, v), additive: !NOT_ADDITIVE.includes(k), lowerIsBetter: k === 'cpql' }))
}

export function ContentBoard({ rows, currency, testId = 'content-board' }: { rows: ContentRow[]; currency: string; testId?: string }) {
  const { t, i18n } = useTranslation()

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  const metrics = metricsOf(rows as unknown as Record<string, unknown>[], CONTENT_KEYS, (k) => t(`share.metric.${k}`), (k, v) =>
    ['spend', 'cpql'].includes(k) ? formatMoneyCompact(v, currency, i18n.language) : ['ctr', 'fatigue'].includes(k) ? `${v}%` : formatNumber(v, i18n.language))
  const ranked: RankedRow[] = rows.map((r, i) => ({ key: `${r.name}-${i}`, label: r.name, color: platformColor(r.platform ?? ''), values: r as unknown as Record<string, number | null>, ...(r.previous ? { previous: r.previous } : {}) }))

  return <RankedRingBoard rows={ranked} metrics={metrics} initialMetric={metrics.find((m) => m.key === 'qualified')?.key} testId={testId} />
}

export function SiteBoard({ rows, testId = 'site-board' }: { rows: SiteRow[]; testId?: string }) {
  const { t, i18n } = useTranslation()

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  const metrics = metricsOf(rows as unknown as Record<string, unknown>[], SITE_KEYS, (k) => t(`share.metric.${k}`), (_k, v) => formatNumber(v, i18n.language))
  const ranked: RankedRow[] = rows.map((r, i) => ({ key: `${r.name}-${i}`, label: r.name, color: platformColor(r.channel), values: r as unknown as Record<string, number | null>, ...(r.previous ? { previous: r.previous } : {}) }))

  return <RankedRingBoard rows={ranked} metrics={metrics} initialMetric={metrics.find((m) => m.key === 'leads')?.key} testId={testId} />
}

/** The report's own sections: what the server put in the payload, nothing more. */
export function ContentSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const rows = ctx.data.content ?? []

  if (rows.length === 0) return null

  return (
    <Card data-testid="shared-content"><CardBody>
      <h2 className="t-card-title mb-3">{t('share.section.content')}</h2>
      <ContentBoard rows={rows} currency={ctx.data.report.currency} />
    </CardBody></Card>
  )
}

export function SiteSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const rows = ctx.data.site ?? []

  if (rows.length === 0) return null

  return (
    <Card data-testid="shared-site"><CardBody>
      <h2 className="t-card-title mb-3">{t('share.section.site')}</h2>
      <SiteBoard rows={rows} />
    </CardBody></Card>
  )
}

const AD_KEYS = ['qualified', 'leads', 'won', 'spend', 'cpl']

/** Ads one by one, and the same ads against the period before (`previous_<figure>`): a rate or a cost never feeds the ring. */
export function AdsBoard({ rows, currency, compare = false, testId = 'ads-board' }: { rows: Record<string, unknown>[]; currency: string; compare?: boolean; testId?: string }) {
  const { t, i18n } = useTranslation()

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  const keys = compare ? AD_KEYS.flatMap((k) => [k, `previous_${k}`]) : AD_KEYS
  const base = (k: string) => k.replace('previous_', '')
  const metrics = keys.filter((k) => rows.some((r) => r[k] !== undefined)).map((k) => ({
    key: k,
    label: k.startsWith('previous_') ? `${t(`share.metric.${base(k)}`)} · ${t('share.metric.previous')}` : t(`share.metric.${k}`),
    format: (v: number) => (['spend', 'cpl'].includes(base(k)) ? formatMoneyCompact(v, currency, i18n.language) : formatNumber(v, i18n.language)),
    additive: !['cpl'].includes(base(k)) && !k.startsWith('previous_'),
  }))
  const ranked: RankedRow[] = rows.map((r, i) => ({ key: `${String(r.name)}-${i}`, label: String(r.name), color: platformColor(String(r.platform ?? '')), values: r as unknown as Record<string, number | null> }))

  return <RankedRingBoard rows={ranked} metrics={metrics} initialMetric={metrics.find((m) => m.key === 'qualified')?.key} testId={testId} />
}

export function FormsBoard({ rows, testId = 'forms-board' }: { rows: { name: string; leads: number; qualified: number; won: number }[]; testId?: string }) {
  const { t, i18n } = useTranslation()

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  const metrics = ['qualified', 'leads', 'won'].map((k) => ({ key: k, label: t(`share.metric.${k}`), format: (v: number) => formatNumber(v, i18n.language), additive: true }))
  const ranked: RankedRow[] = rows.map((r, i) => ({ key: `${r.name}-${i}`, label: r.name, color: platformColor('landing_page'), values: r as unknown as Record<string, number | null> }))

  return <RankedRingBoard rows={ranked} metrics={metrics} initialMetric="leads" testId={testId} />
}

export function AdsSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const rows = ctx.data.ads ?? []

  if (rows.length === 0) return null

  return (
    <Card data-testid="shared-ads"><CardBody>
      <h2 className="t-card-title mb-3">{t('share.section.ads')}</h2>
      <AdsBoard rows={rows as unknown as Record<string, unknown>[]} currency={ctx.data.report.currency} />
    </CardBody></Card>
  )
}

export function AdComparisonSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const rows = ctx.data.ad_comparison ?? []

  if (rows.length === 0) return null

  return (
    <Card data-testid="shared-ad-comparison"><CardBody>
      <h2 className="t-card-title mb-3">{t('share.section.ad_comparison')}</h2>
      <AdsBoard rows={rows} currency={ctx.data.report.currency} compare testId="ad-comparison-board" />
    </CardBody></Card>
  )
}

export function FormsSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const rows = ctx.data.forms ?? []

  if (rows.length === 0) return null

  return (
    <Card data-testid="shared-forms"><CardBody>
      <h2 className="t-card-title mb-3">{t('share.section.forms')}</h2>
      <FormsBoard rows={rows} />
    </CardBody></Card>
  )
}
