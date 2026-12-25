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
export interface ContentRow { name: string; platform: string | null; leads: number; qualified: number; won: number; ctr?: number | null; fatigue?: number | null; spend?: number | null; cpql?: number | null }
export interface SiteRow { name: string; channel: string; clicks: number; visitors: number; leads: number; qualified: number; won: number }

const CONTENT_KEYS = ['qualified', 'leads', 'won', 'ctr', 'fatigue', 'spend', 'cpql']
const SITE_KEYS = ['clicks', 'visitors', 'leads', 'qualified', 'won']
/** A rate, a cost or a score is not a part of a whole: it never feeds the ring. */
const NOT_ADDITIVE = ['ctr', 'fatigue', 'cpql']

function metricsOf(rows: Record<string, unknown>[], keys: string[], label: (k: string) => string, fmt: (k: string, v: number) => string): RankedMetric[] {
  return keys.filter((k) => rows.some((r) => r[k] !== undefined)).map((k) => ({ key: k, label: label(k), format: (v: number) => fmt(k, v), additive: !NOT_ADDITIVE.includes(k) }))
}

export function ContentBoard({ rows, currency, testId = 'content-board' }: { rows: ContentRow[]; currency: string; testId?: string }) {
  const { t, i18n } = useTranslation()

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  const metrics = metricsOf(rows as unknown as Record<string, unknown>[], CONTENT_KEYS, (k) => t(`share.metric.${k}`), (k, v) =>
    ['spend', 'cpql'].includes(k) ? formatMoneyCompact(v, currency, i18n.language) : ['ctr', 'fatigue'].includes(k) ? `${v}%` : formatNumber(v, i18n.language))
  const ranked: RankedRow[] = rows.map((r, i) => ({ key: `${r.name}-${i}`, label: r.name, color: platformColor(r.platform ?? ''), values: r as unknown as Record<string, number | null> }))

  return <RankedRingBoard rows={ranked} metrics={metrics} initialMetric={metrics.find((m) => m.key === 'qualified')?.key} testId={testId} />
}

export function SiteBoard({ rows, testId = 'site-board' }: { rows: SiteRow[]; testId?: string }) {
  const { t, i18n } = useTranslation()

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  const metrics = metricsOf(rows as unknown as Record<string, unknown>[], SITE_KEYS, (k) => t(`share.metric.${k}`), (_k, v) => formatNumber(v, i18n.language))
  const ranked: RankedRow[] = rows.map((r, i) => ({ key: `${r.name}-${i}`, label: r.name, color: platformColor(r.channel), values: r as unknown as Record<string, number | null> }))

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
