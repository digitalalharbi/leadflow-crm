import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { BarChart3 } from 'lucide-react'
import { FunnelBoard, RankedRingBoard, TrendsBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { SERIES, OTHER } from '@/components/charts/palette'
import { fetchSalesTeam, type SalesTeamRow } from '@/features/conversations'
import { formatNumber } from '@/lib/format'
import { beforeOf, rangeLabel, sumOf } from './boardKit'

const STAGES = ['leads', 'contacted', 'qualified', 'appointments', 'won'] as const

/**
 * The sales team on the three shared boards: the funnel of everything the team was given (with the
 * step that leaked most), the people on one ring and ranked list whose chips switch what both
 * measure, and this period against the one before. Response time is not ranked here — a ranking
 * that puts the slowest first reads as the best — it lives in the per-person cards above.
 */
export function TeamBoard({ filters, translateError }: { filters: Record<string, unknown>; translateError: (e: unknown) => string }) {
  const { t, i18n } = useTranslation()
  const from = typeof filters.date_from === 'string' ? filters.date_from : undefined
  const to = typeof filters.date_to === 'string' ? filters.date_to : undefined
  const before = beforeOf(from, to)

  const now = useQuery({ queryKey: ['reports-team', filters], queryFn: () => fetchSalesTeam(filters) })
  const earlier = useQuery({
    queryKey: ['reports-team-before', filters, before],
    queryFn: () => fetchSalesTeam({ ...filters, date_from: before?.from, date_to: before?.to }),
    enabled: before !== null,
  })

  if (now.isError) return <Card><ErrorState message={translateError(now.error)} onRetry={() => void now.refetch()} /></Card>
  if (now.isLoading || !now.data) return <Skeleton className="h-64" />

  const rows = now.data.rows
  if (rows.length === 0) return <Card><EmptyState icon={<BarChart3 className="size-6" />} title={t('reports.empty')} /></Card>

  const num = (v: number) => formatNumber(v, i18n.language)
  const label = (key: string) => t(`campaignQuality.${key}`)
  const total = (list: SalesTeamRow[] | undefined, key: (typeof STAGES)[number]) => (list ? sumOf(list, key) : null)

  const ranked: RankedRow[] = rows.map((r, i) => ({
    key: r.user_id ?? `n${i}`,
    label: r.name,
    color: SERIES[i] ?? OTHER,
    values: { leads: r.leads, contacted: r.contacted, replied: r.replied, qualified: r.qualified, appointments: r.appointments, won: r.won, qualification_rate: r.qualification_rate, win_rate: r.win_rate },
  }))
  const metrics: RankedMetric[] = [
    ...(['leads', 'contacted', 'replied', 'qualified', 'appointments', 'won'] as const).map((k) => ({ key: k, label: label(k), format: num })),
    { key: 'qualification_rate', label: label('qualificationRate'), format: (v: number) => `${num(v)}%`, additive: false },
    { key: 'win_rate', label: label('winRate'), format: (v: number) => `${num(v)}%`, additive: false },
  ]

  return (
    <div className="space-y-3" data-testid="team-boards">
      <div className="grid gap-3 lg:grid-cols-12">
        <Card className="lg:col-span-5" data-testid="team-funnel-card"><CardBody>
          <FunnelBoard testId="team-funnel" stages={STAGES.map((k) => ({ key: k, label: label(k), count: total(rows, k) }))} />
        </CardBody></Card>
        <Card className="lg:col-span-7"><CardBody>
          <h2 className="t-card-title mb-3">{t('reports.bySalesRep')}</h2>
          <RankedRingBoard testId="team-board" rows={ranked} metrics={metrics} initialMetric="won" />
        </CardBody></Card>
      </div>
      {before && (
        <Card><CardBody>
          <h2 className="t-card-title mb-3">{t('boards.compare')}</h2>
          <TrendsBoard testId="team-trends" currentLabel={rangeLabel(from, to)} previousLabel={rangeLabel(before.from, before.to)}
            rows={STAGES.map((k) => ({ key: k, label: label(k), current: total(rows, k), previous: total(earlier.data?.rows, k), format: num }))} />
        </CardBody></Card>
      )}
    </div>
  )
}
