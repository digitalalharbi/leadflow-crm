import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowDownUp } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ChangePill } from './ChangePill'
import { changeKind, isNum, pctChange } from './boardMath'
import { Hint } from './Hint'
import { cn } from '@/lib/cn'

export interface TrendRow {
  key: string
  label: string
  current: number | null | undefined
  previous: number | null | undefined
  format: (v: number) => string
  /** Lower is better: cost, response time. */
  invert?: boolean
  /** The list this figure opens; absent when the figure is not a count of leads. */
  href?: string | null
}

type Filter = 'all' | 'good' | 'bad'

/**
 * Board three: this period against the one before, a row per figure. Two bars on one scale, the
 * values, and the stock-style pill. The change is worked out here from the raw numbers — what was
 * sent, not what was rounded for display — and a figure with no earlier value says so with a dash.
 */
export function TrendsBoard({ rows, currentLabel, previousLabel, className, testId = 'trends-board' }: {
  rows: TrendRow[]
  currentLabel: string
  previousLabel: string
  className?: string
  testId?: string
}) {
  const { t } = useTranslation()
  const [filter, setFilter] = useState<Filter>('all')
  const [bySize, setBySize] = useState(false)

  const prepared = useMemo(() => rows.map((r) => ({ ...r, change: pctChange(r.current, r.previous) })), [rows])
  const shown = useMemo(() => {
    const kept = filter === 'all' ? prepared : prepared.filter((r) => changeKind(r.change, r.invert) === filter)

    return bySize ? kept.slice().sort((a, b) => Math.abs(b.change ?? -1) - Math.abs(a.change ?? -1)) : kept
  }, [prepared, filter, bySize])

  return (
    <section className={cn('min-w-0 space-y-2', className)} data-testid={testId}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div role="group" aria-label={t('boards.filter')} className="flex flex-wrap gap-1">
          {(['all', 'good', 'bad'] as const).map((f) => (
            <button key={f} type="button" aria-pressed={filter === f} data-testid={`trends-filter-${f}`} onClick={() => setFilter(f)}
              className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.875rem] font-semibold', filter === f ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
              {t(`boards.filters.${f}`)}
            </button>
          ))}
        </div>
        <span className="flex items-center gap-1">
          <button type="button" aria-pressed={bySize} data-testid="trends-sort" title={t('boards.sortChange')} aria-label={t('boards.sortChange')} onClick={() => setBySize((v) => !v)}
            className={cn('pressable inline-flex size-7 items-center justify-center rounded-full', bySize ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
            <ArrowDownUp className="size-3.5" aria-hidden />
          </button>
          <Hint text={t('boards.trendsHint', { now: currentLabel, before: previousLabel })} />
        </span>
      </div>

      {shown.length === 0 ? (
        <p className="py-5 text-center text-[var(--color-ink-muted)]" data-testid="trends-empty">—</p>
      ) : (
        <ul className="divide-y divide-[var(--color-line)]">
          {shown.map((r) => {
            const top = Math.max(isNum(r.current) ? r.current : 0, isNum(r.previous) ? r.previous : 0, 1)

            return (
              <li key={r.key} data-testid={`trend-${r.key}`} className="grid min-w-0 grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-3 gap-y-1 py-2 sm:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_auto_auto_auto]">
                {r.href ? <Link to={r.href} className="truncate text-[0.9375rem] font-medium hover:underline" title={r.label} data-testid={`trend-${r.key}-open`}>{r.label}</Link> : <span className="truncate text-[0.9375rem] font-medium" title={r.label}>{r.label}</span>}
                <span className="hidden min-w-0 space-y-1 sm:block" aria-hidden>
                  <span className="block h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]"><span className="block h-full rounded-full bg-[var(--brand)]" style={{ width: `${isNum(r.current) ? Math.max(2, (r.current / top) * 100) : 0}%` }} /></span>
                  <span className="block h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]"><span className="block h-full rounded-full bg-[var(--color-border-strong)]" style={{ width: `${isNum(r.previous) ? Math.max(2, (r.previous / top) * 100) : 0}%` }} /></span>
                </span>
                <span className="text-end text-[1rem] font-bold tabular-nums" dir="ltr" data-testid={`trend-${r.key}-now`}>{isNum(r.current) ? r.format(r.current) : '—'}</span>
                <span className="hidden w-20 truncate text-end text-[0.875rem] tabular-nums text-[var(--color-ink-muted)] sm:block" dir="ltr" data-testid={`trend-${r.key}-before`}>{isNum(r.previous) ? r.format(r.previous) : '—'}</span>
                <ChangePill change={r.change} invert={r.invert} />
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}
