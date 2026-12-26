import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowDownUp, Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { arcs } from '@/components/visual/Donut'
import { isNum, pctChange, rankRows, shareOf, type RankRow } from './boardMath'
import { ChangePill } from './ChangePill'
import { cn } from '@/lib/cn'

export interface RankedRow extends RankRow { color: string; /** The list this row counts: the row's name opens it. */ href?: string
  /** The same values a period earlier. Present only when the page compares: a change pill per row, a dash for a value that was absent then. */
  previous?: Record<string, number | null | undefined> }
/** `additive: false` is for rates: the ring and the share column would add percentages, so they stay empty. */
export interface RankedMetric { key: string; label: string; format: (v: number) => string; additive?: boolean; /** A cost or a wait: a fall is the good direction, so the change pill is inverted. */ lowerIsBetter?: boolean }

const R = 42
const C = 2 * Math.PI * R

/**
 * Board two: a ring and a ranked list in ONE component. The metric chips switch what both measure,
 * the header sorts, the search narrows, and pointing at a row lights its arc. Rows with no value for
 * the chosen metric stay in the list with a dash and are left out of the ring — never drawn as zero.
 */
export function RankedRingBoard({ rows, metrics, initialMetric, limit = 8, className, testId = 'ranked-ring-board' }: {
  rows: RankedRow[]
  metrics: RankedMetric[]
  initialMetric?: string
  limit?: number
  className?: string
  testId?: string
}) {
  const { t } = useTranslation()
  const [metric, setMetric] = useState(initialMetric ?? metrics[0]?.key ?? '')
  const [sort, setSort] = useState<'value' | 'name'>('value')
  const [dir, setDir] = useState<'desc' | 'asc'>('desc')
  const [query, setQuery] = useState('')
  const [all, setAll] = useState(false)
  const [active, setActive] = useState<string | null>(null)
  const current = metrics.find((m) => m.key === metric) ?? metrics[0]

  const ordered = useMemo(() => rankRows(rows, { metric, sort, dir, query }), [rows, metric, sort, dir, query])
  const shown = all ? ordered : ordered.slice(0, limit)
  const positive = rows.filter((r) => isNum(r.values[metric]) && (r.values[metric] as number) > 0)
  const total = positive.reduce((s, r) => s + (r.values[metric] as number), 0)
  const additive = current?.additive !== false
  const slices = !additive ? [] : arcs(positive.map((r) => ({ key: r.key, value: r.values[metric] as number })))
  const colorOf = (key: string) => rows.find((r) => r.key === key)?.color ?? 'var(--brand)'
  const max = Math.max(...rows.map((r) => (isNum(r.values[metric]) ? (r.values[metric] as number) : 0)), 1)

  const toggleSort = (next: 'value' | 'name') => {
    if (sort === next) setDir((d) => (d === 'desc' ? 'asc' : 'desc'))
    else { setSort(next); setDir('desc') }
  }

  if (rows.length === 0 || !current) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid={`${testId}-empty`}>—</p>

  return (
    <section className={cn('min-w-0 space-y-3', className)} data-testid={testId}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div role="group" aria-label={t('boards.metric')} className="flex min-w-0 flex-wrap gap-1">
          {metrics.map((m) => (
            <button key={m.key} type="button" aria-pressed={metric === m.key} data-testid={`ranked-metric-${m.key}`} onClick={() => setMetric(m.key)}
              className={cn('pressable max-w-36 truncate rounded-full px-2.5 py-0.5 text-[0.875rem] font-semibold', metric === m.key ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
              {m.label}
            </button>
          ))}
        </div>
        {rows.length > 5 && (
          <label className="relative min-w-0 max-w-44 flex-1">
            <Search className="pointer-events-none absolute start-2 top-1/2 size-3.5 -translate-y-1/2 text-[var(--color-ink-subtle)]" aria-hidden />
            <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('boards.search')} aria-label={t('boards.search')} data-testid="ranked-search"
              className="h-8 w-full min-w-0 rounded-full border border-[var(--color-line)] bg-[var(--color-surface)] ps-7 pe-2 text-[0.875rem]" />
          </label>
        )}
      </div>

      <div className="grid min-w-0 items-center gap-4 sm:grid-cols-[9rem_minmax(0,1fr)]">
        <div className="relative mx-auto size-36 sm:size-36" data-testid="ranked-ring">
          <svg viewBox="0 0 100 100" className="size-full -rotate-90" role="img" aria-label={current.label}>
            <circle cx="50" cy="50" r={R} fill="none" stroke="var(--color-chrome-fill)" strokeWidth="11" />
            {slices.map((s) => (
              <circle key={s.key} cx="50" cy="50" r={R} fill="none" stroke={colorOf(s.key)} strokeWidth={active === s.key ? 14 : 11}
                strokeDasharray={`${Math.max(0, s.fraction * C - 1.5)} ${C}`} strokeDashoffset={-s.start * C} opacity={active && active !== s.key ? 0.35 : 1}
                data-testid={`ranked-arc-${s.key}`} />
            ))}
          </svg>
          <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
            <span className="pointer-events-auto line-clamp-2 max-w-[5.5rem] break-words text-[0.75rem] leading-tight text-[var(--color-ink-muted)]" title={current.label}>{current.label}</span>
            <span className="max-w-[5.5rem] truncate text-[1.125rem] font-bold tabular-nums" dir="ltr" data-testid="ranked-total">{additive && total > 0 ? current.format(total) : '—'}</span>
          </div>
        </div>

        <div className="min-w-0">
          <div className="mb-1 flex items-center justify-between gap-2 px-1">
            <button type="button" onClick={() => toggleSort('name')} aria-pressed={sort === 'name'} data-testid="ranked-sort-name" className="pressable t-caption inline-flex min-h-6 items-center gap-1">
              {t('boards.sortName')}{sort === 'name' && <ArrowDownUp className="size-3" aria-hidden />}
            </button>
            <button type="button" onClick={() => toggleSort('value')} aria-pressed={sort === 'value'} data-testid="ranked-sort-value" className="pressable t-caption inline-flex min-h-6 items-center gap-1">
              {current.label}{sort === 'value' && <ArrowDownUp className="size-3" aria-hidden />}
            </button>
          </div>
          <ul className="space-y-0.5" data-testid="ranked-list">
            {shown.map((r) => {
              const v = r.values[metric]
              const share = additive ? shareOf(v, total) : null

              return (
                <li key={r.key} data-testid={`ranked-row-${r.key}`} onMouseEnter={() => setActive(r.key)} onMouseLeave={() => setActive(null)}
                  className={cn('grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 rounded-lg px-1.5 py-1', active === r.key && 'bg-[var(--color-surface-muted)]')}>
                  <span className="flex min-w-0 items-center gap-1.5" title={r.label}>
                    <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: r.color }} />
                    {r.href
                      ? <Link to={r.href} className="truncate text-[0.9375rem] font-medium hover:underline" data-testid={`ranked-link-${r.key}`}>{r.label}</Link>
                      : <span className="truncate text-[0.9375rem] font-medium">{r.label}</span>}
                  </span>
                  <span className="flex items-center gap-1.5">
                    {share !== null && <span className="t-caption tabular-nums" dir="ltr">{Math.round(share)}%</span>}
                    <span className="min-w-12 text-end text-[0.9375rem] font-bold tabular-nums" dir="ltr">{isNum(v) ? current.format(v) : '—'}</span>
                    {r.previous && <ChangePill invert={current.lowerIsBetter} change={pctChange(v, r.previous[metric])} />}
                  </span>
                  <span className="col-span-2 mt-0.5 block h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
                    <span className="block h-full rounded-full" style={{ width: `${isNum(v) && v > 0 ? Math.max(2, (v / max) * 100) : 0}%`, background: r.color }} />
                  </span>
                </li>
              )
            })}
            {shown.length === 0 && <li className="py-3 text-center text-[var(--color-ink-muted)]" data-testid="ranked-none">—</li>}
          </ul>
          {ordered.length > limit && (
            <button type="button" data-testid="ranked-more" onClick={() => setAll((v) => !v)} className="pressable mt-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-semibold">
              {all ? t('boards.less') : t('boards.more', { count: ordered.length - limit })}
            </button>
          )}
        </div>
      </div>
    </section>
  )
}
