import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, Skeleton } from '@/components/ui'
import { OptionChips, RankedRingBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { platformColor } from '@/components/charts'
import type { WinLossData, WinLossRow } from '@/features/pipelineForecast'
import { formatNumber } from '@/lib/format'

type Dimension = 'source' | 'campaign' | 'owner' | 'reason'
const DIMENSIONS: Dimension[] = ['source', 'campaign', 'owner', 'reason']

const COLORS = ['var(--brand)', 'var(--color-status-contacted)', 'var(--color-status-qualified)', 'var(--color-status-won)', 'var(--color-status-appointment)', 'var(--color-status-lost)', 'var(--color-status-replied)', 'var(--color-status-negotiation)']

const rate = (v: number) => `${v}%`

/** The list filter each row opens: the same predicate the row's count came from. */
function listParam(by: Exclude<Dimension, 'reason'>, key: string): string {
  const value = encodeURIComponent(key)

  return by === 'source' ? `platform[]=${value}` : by === 'campaign' ? `campaign_name=${value}` : `assigned_to[]=${value}`
}

/**
 * Who wins and why leads are lost: one ring and ranking, the question chosen with chips. A rate is
 * won ÷ (won + lost) of the same group, so open leads are in neither side; a group with nothing closed
 * has a dash. The name of a row opens the won leads behind it.
 */
export function WinLossBoard({ data }: { data: WinLossData | undefined }) {
  const { t, i18n } = useTranslation()
  const [by, setBy] = useState<Dimension>('source')

  if (!data) return <Skeleton className="h-64" />

  const num = (v: number) => formatNumber(v, i18n.language)

  let rows: RankedRow[]
  let metrics: RankedMetric[]
  let initial: string

  if (by === 'reason') {
    rows = data.reason.rows.map((r, i) => ({
      key: r.key,
      label: r.label ?? t('pipelineForecast.unspecified'),
      color: COLORS[i % COLORS.length],
      href: `/leads?status[]=lost&lost_reason[]=${encodeURIComponent(r.key)}`,
      values: { lost: r.count, share: r.share },
    }))
    metrics = [
      { key: 'lost', label: t('pipelineForecast.metric.lost'), format: num },
      { key: 'share', label: t('pipelineForecast.metric.share'), format: rate, additive: false },
    ]
    initial = 'lost'
  } else {
    const source: WinLossRow[] = data[by]
    rows = source.map((r, i) => ({
      key: r.key,
      label: by === 'source' ? t(`platforms.${r.key}`, { defaultValue: r.label ?? r.key }) : by === 'owner' && r.key === 'unassigned' ? t('pipelineBoard.unassigned') : r.label ?? r.key,
      color: by === 'source' ? platformColor(r.key) : COLORS[i % COLORS.length],
      href: `/leads?status[]=won&${listParam(by, r.key)}`,
      values: { win_rate: r.win_rate, closed: r.closed, won: r.won, lost: r.lost },
    }))
    metrics = [
      { key: 'win_rate', label: t('pipelineForecast.metric.rate'), format: rate, additive: false },
      { key: 'closed', label: t('pipelineForecast.metric.closed'), format: num },
      { key: 'won', label: t('pipelineForecast.metric.won'), format: num },
      { key: 'lost', label: t('pipelineForecast.metric.lost'), format: num },
    ]
    initial = 'win_rate'
  }

  return (
    <Card data-testid="win-loss-board">
      <CardBody>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 className="t-card-title">
            {t('pipelineForecast.winLoss')}
            <span className="ms-2 text-[0.9375rem] font-bold tabular-nums text-[var(--color-ink-muted)]" dir="ltr" data-testid="win-loss-rate">{data.closed.win_rate === null ? '—' : `${data.closed.win_rate}%`}</span>
          </h2>
          <OptionChips label={t('pipelineForecast.by')} testId="win-loss-by" value={by} onChange={(k) => setBy(k as Dimension)} options={DIMENSIONS.map((k) => ({ key: k, label: t(`pipelineForecast.dim.${k}`) }))} />
        </div>
        <RankedRingBoard key={by} rows={rows} metrics={metrics} initialMetric={initial} testId="win-loss-ranked" />
      </CardBody>
    </Card>
  )
}
