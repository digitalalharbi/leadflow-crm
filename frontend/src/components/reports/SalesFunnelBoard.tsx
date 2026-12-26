import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { FunnelBoard, RankedRingBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import type { Ctx } from './ReportSections'
import { FunnelDefinitions } from './FunnelDefinitions'

const PALETTE = ['var(--brand)', 'var(--color-warning)', 'var(--color-danger)', 'var(--color-success)', 'var(--color-ink-muted)']

/**
 * The sales funnel as one view: the stages with their rates and cost, and under them why people were lost, ranked.
 * Both halves come from one server cohort, so the lost count in the funnel and the reasons below it cannot disagree.
 * A half the report left out is simply not drawn; a missing figure is a dash.
 */
export function SalesFunnelSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const d = ctx.data.sales_funnel

  if (!d) return null

  const reasons = d.losses?.rows ?? []
  const metrics: RankedMetric[] = ([
    { key: 'count', label: t('reportView.intel.lostCount'), format: (v) => ctx.num(v) },
    { key: 'share', label: t('reportView.intel.lostShare'), format: (v) => `${v}%`, additive: false },
  ] as RankedMetric[]).filter((m) => reasons.some((r) => (r as Record<string, unknown>)[m.key] !== undefined))
  const ranked: RankedRow[] = reasons.map((r, i) => ({ key: r.key, label: r.label ?? t('reportView.intel.unspecified'), color: PALETTE[i % PALETTE.length], values: { count: r.count ?? null, share: r.share ?? null } }))

  return (
    <Card data-testid="shared-sales-funnel"><CardBody>
      <h2 className="t-card-title mb-3 flex items-center gap-1.5">{t('share.section.sales_funnel')}<FunnelDefinitions steps={d.stages} /></h2>
      <FunnelBoard testId="sales-funnel-board" stages={d.stages.map((s) => ({ key: s.key, href: s.href, label: t(`revenue.step.${s.key}`, { defaultValue: t(`status.${s.key}`) }), count: s.count, cost: s.cost != null ? ctx.money(s.cost) : null, ...('previous' in s ? { previous: s.previous } : {}) }))} />
      {d.losses && (
        <div className="mt-4 border-t border-[var(--color-line)] pt-4">
          <h3 className="t-card-title mb-3">{t('reportView.intel.lossTitle')}</h3>
          {reasons.length === 0 || metrics.length === 0
            ? <p className="py-4 text-center text-[var(--color-ink-muted)]" data-testid="sales-funnel-losses-empty">—</p>
            : <RankedRingBoard rows={ranked} metrics={metrics} testId="sales-funnel-losses" />}
        </div>
      )}
    </CardBody></Card>
  )
}
