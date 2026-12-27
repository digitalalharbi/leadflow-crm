import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, ErrorState, Skeleton } from '@/components/ui'
import { platformColor } from '@/components/charts'
import { barWidth } from '@/components/boards/boardMath'
import { useBreakdown, type BreakdownDimension } from '@/features/breakdown'
import type { BoardFilters } from '@/features/reportBoards'
import { formatNumber } from '@/lib/format'

const SHOWN = 5

/** One dimension as a small card: its biggest values as bars, each opening the list it counted. */
function DimensionCard({ dimension, label, filters }: { dimension: string; label: string; filters: BoardFilters }) {
  const { t, i18n } = useTranslation()
  const num = (n: number) => formatNumber(n, i18n.language)
  const { data, isError, refetch } = useBreakdown(dimension, { date_from: filters.date_from, date_to: filters.date_to, project_id: filters.project_id, platform: filters['platform[]'] })
  if (isError) return <ErrorState onRetry={() => void refetch()} />
  const rows = [...(data?.rows ?? [])].sort((a, b) => Number(a.value === null) - Number(b.value === null) || (b.count ?? 0) - (a.count ?? 0)).slice(0, SHOWN)
  const top = Math.max(0, ...rows.map((r) => r.count ?? 0))

  return (
    <Card data-testid={`breakdown-card-${dimension}`}><CardBody className="space-y-2">
      <div className="flex items-baseline justify-between gap-2">
        <h3 className="truncate text-[0.9375rem] font-semibold" title={label}>{label}</h3>
        <span className="shrink-0 tabular-nums text-[0.8125rem] text-[var(--color-ink-muted)]" dir="ltr">{data ? num(data.total) : '—'}</span>
      </div>
      {!data ? <Skeleton className="h-24" /> : rows.length === 0 ? <p className="py-4 text-center text-[var(--color-ink-muted)]">—</p> : (
        <ul className="space-y-1">
          {rows.map((r, i) => {
            const name = r.value === null ? t('breakdown.unset') : r.label ? r.label : dimension === 'platform' ? t(`platforms.${r.value}`, { defaultValue: r.value }) : r.value
            const color = dimension === 'platform' && r.value ? platformColor(r.value) : `color-mix(in srgb, var(--brand) ${Math.max(35, 100 - i * 12)}%, transparent)`
            const body = (
              <>
                <span className="flex min-w-0 items-center justify-between gap-2 text-[0.875rem]">
                  <span className="truncate" title={name}>{name}</span>
                  <b className="shrink-0 tabular-nums" dir="ltr">{r.count === undefined ? '—' : num(r.count)}</b>
                </span>
                <span className="mt-0.5 block h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" dir="ltr" aria-hidden>
                  <span data-chart-mark className="block h-full rounded-full" style={{ width: `${barWidth(r.count ?? 0, top, 4)}%`, background: r.value === null ? 'var(--color-ink-muted)' : color }} />
                </span>
              </>
            )

            return <li key={`${r.value ?? 'none'}-${i}`}>{r.href ? <Link to={r.href} data-testid="breakdown-panel-row" className="pressable block min-w-0 rounded-lg px-1.5 py-1">{body}</Link> : <div className="block min-w-0 rounded-lg px-1.5 py-1 opacity-80">{body}</div>}</li>
          })}
        </ul>
      )}
    </CardBody></Card>
  )
}

/** Every dimension at once, one card each: the page a spreadsheet of side-by-side pivot tables used to be. */
export function BreakdownPanel({ dimensions, filters }: { dimensions: BreakdownDimension[]; filters: BoardFilters }) {
  const { t } = useTranslation()

  return (
    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-testid="breakdown-panel">
      {dimensions.map((d) => <DimensionCard key={d.key} dimension={d.key} label={d.label ?? t(`breakdown.dimension.${d.key}`)} filters={filters} />)}
    </div>
  )
}
