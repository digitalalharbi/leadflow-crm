import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards'
import { useBreakdownCross, type BreakdownDimension } from '@/features/breakdown'
import type { BoardFilters } from '@/features/reportBoards'
import { formatNumber } from '@/lib/format'

/** Short enough for a phone cell: up to 9,999 whole, then 12K, 1.2M. The exact number is the cell's tooltip. */
const short = (n: number) => (n < 10_000 ? String(n) : n < 1_000_000 ? `${Math.round(n / 1000)}K` : `${(n / 1_000_000).toFixed(1)}M`)

/**
 * One dimension against another as a heat grid: the row says what, the column says how it ended, the shade says how many.
 * Every cell with a count opens the list it counted (the number is that list's length); a missing value is a labelled row
 * or column with no link. What falls outside the eight shown columns is counted in the footer, never dropped.
 */
export function BreakdownCross({ dimensions, filters }: { dimensions: BreakdownDimension[]; filters: BoardFilters }) {
  const { t, i18n } = useTranslation()
  const columns = dimensions.filter((d) => d.kind === 'column')
  const [row, setRow] = useState('platform')
  const [col, setCol] = useState('status')
  const { data, isError } = useBreakdownCross(row, col, { date_from: filters.date_from, date_to: filters.date_to, project_id: filters.project_id, platform: filters['platform[]'] })
  const num = (n: number) => formatNumber(n, i18n.language)
  const name = (d: BreakdownDimension) => d.label ?? t(`breakdown.dimension.${d.key}`)
  const label = (dim: string, v: string | null) => (v === null ? t('breakdown.unset') : dim === 'platform' ? t(`platforms.${v}`, { defaultValue: v }) : dim === 'status' ? t(`status.${v}`, { defaultValue: v }) : v)
  const top = Math.max(1, ...(data?.cells.map((c) => c.count) ?? [1]))
  const at = (r: string | null, c: string | null) => data?.cells.find((x) => x.row === r && x.col === c)

  return (
    <div className="space-y-2" data-testid="breakdown-cross">
      <OptionChips label={t('breakdown.crossRows')} testId="cross-row" value={row} onChange={(v) => { setRow(v); if (v === col) setCol(columns.find((d) => d.key !== v)?.key ?? col) }} options={columns.map((d) => ({ key: d.key, label: name(d) }))} />
      <OptionChips label={t('breakdown.crossCols')} testId="cross-col" value={col} onChange={(v) => { setCol(v); if (v === row) setRow(columns.find((d) => d.key !== v)?.key ?? row) }} options={columns.map((d) => ({ key: d.key, label: name(d) }))} />
      {isError ? <p className="py-4 text-center text-[var(--color-ink-muted)]">—</p> : !data ? <Skeleton className="h-40" /> : data.rows.length === 0 ? <p className="py-4 text-center text-[var(--color-ink-muted)]" data-testid="cross-empty">—</p> : (
        <div className="grid gap-1" style={{ gridTemplateColumns: `minmax(0,1.2fr) repeat(${data.cols.length}, minmax(0,1fr))` }} data-testid="cross-grid" dir="rtl">
          <span />
          {data.cols.map((c, i) => <span key={`h${i}`} className="min-w-0 truncate text-center text-[0.6875rem] sm:text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" title={label(col, c)}>{label(col, c)}</span>)}
          {data.rows.map((r, ri) => (
            <div key={`r${ri}`} className="contents">
              <span className="min-w-0 truncate self-center text-[0.75rem] sm:text-[0.875rem] font-semibold" title={label(row, r)}>{label(row, r)}</span>
              {data.cols.map((c, ci) => {
                const cell = at(r, c)
                const body = cell ? short(cell.count) : '—'
                const exact = cell ? num(cell.count) : undefined
                const shade = cell ? `color-mix(in srgb, var(--brand) ${Math.max(10, Math.round((cell.count / top) * 80))}%, transparent)` : 'var(--color-chrome-fill)'

                return cell?.href
                  ? <Link key={`c${ri}-${ci}`} to={cell.href} data-testid="cross-cell" title={exact} className="pressable min-w-0 overflow-hidden rounded-lg py-1.5 text-center tabular-nums text-[0.6875rem] font-bold sm:text-[0.9375rem]" style={{ background: shade }} dir="ltr">{body}</Link>
                  : <span key={`c${ri}-${ci}`} data-testid={cell ? 'cross-cell-unlinked' : 'cross-cell-empty'} title={exact} className="min-w-0 overflow-hidden rounded-lg py-1.5 text-center tabular-nums text-[0.6875rem] sm:text-[0.9375rem]" style={{ background: shade }} dir="ltr">{body}</span>
              })}
            </div>
          ))}
        </div>
      )}
      {data && data.outside != null && data.outside > 0 && <p className="t-caption text-center" data-testid="cross-outside" dir="ltr">+{num(data.outside)}</p>}
    </div>
  )
}
