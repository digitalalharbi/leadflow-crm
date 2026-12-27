import { ArrowDown, ArrowUp, Search } from 'lucide-react'
import { useMemo, useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

export interface SmartColumn<T> {
  key: string
  label: string
  render: (row: T) => ReactNode
  /** Makes the header a sort control. Absent values sort last, whichever way. */
  sort?: (row: T) => number | string | null | undefined
  /** Narrow screens drop this column instead of scrolling sideways; the row's detail still has it. */
  hideBelow?: 'sm' | 'md'
  align?: 'start' | 'end'
  className?: string
}

const HIDE = { sm: 'max-sm:hidden', md: 'max-md:hidden' }

/**
 * A dense table with a reason to exist: sortable headers, an optional search over the rows' text, rows that open a
 * detail. It scrolls inside its own frame (`maxHeight`), never the page, and the head stays put. Cells clip with an
 * ellipsis; a long name never widens it. Below the width, columns marked `hideBelow` leave instead of the table
 * scrolling sideways. Sorting and searching here act on the rows it was given: a server-paged list keeps ordering on
 * the server and passes no `sort`.
 */
export function SmartTable<T>({ rows, columns, rowKey, onOpen, searchText, defaultSort, maxHeight = '60vh', empty, testId, rowAttrs }: {
  rows: T[]
  columns: SmartColumn<T>[]
  rowKey: (row: T) => string
  onOpen?: (row: T) => void
  /** Turns a row into the text the search looks in. Absent: no search box. */
  searchText?: (row: T) => string
  defaultSort?: { key: string; desc?: boolean }
  maxHeight?: string
  empty?: ReactNode
  testId?: string
  /** Data attributes a list puts on its rows (its own test id, a state): they win over the default row id. */
  rowAttrs?: (row: T) => Record<`data-${string}`, string | undefined>
}) {
  const { t } = useTranslation()
  const [query, setQuery] = useState('')
  const [sort, setSort] = useState<{ key: string; desc: boolean } | null>(defaultSort ? { key: defaultSort.key, desc: defaultSort.desc ?? false } : null)

  const shown = useMemo(() => {
    const needle = query.trim().toLowerCase()
    let out = needle && searchText ? rows.filter((row) => searchText(row).toLowerCase().includes(needle)) : rows
    const column = sort ? columns.find((c) => c.key === sort.key) : undefined

    if (sort && column?.sort) {
      const pick = column.sort
      const present = out.filter((row) => pick(row) !== null && pick(row) !== undefined)
      const absent = out.filter((row) => pick(row) === null || pick(row) === undefined)
      present.sort((a, b) => {
        const x = pick(a) as number | string
        const y = pick(b) as number | string
        const order = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y))

        return sort.desc ? -order : order
      })
      out = [...present, ...absent]
    }

    return out
  }, [rows, columns, query, sort, searchText])

  const flip = (key: string) => setSort((current) => (current?.key === key ? (current.desc ? null : { key, desc: true }) : { key, desc: false }))

  return (
    <div data-testid={testId} className="min-w-0 overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-border)] bg-[var(--color-surface-raised)]">
      {searchText && (
        <label className="flex min-h-[var(--row-h)] items-center gap-2 border-b border-[var(--color-border)] px-[var(--row-px)]">
          <Search className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
          <input value={query} onChange={(event) => setQuery(event.target.value)} placeholder={t('common.search')} aria-label={t('common.search')} data-testid="smart-search" className="min-w-0 flex-1 bg-transparent text-[0.9375rem] outline-none" />
        </label>
      )}
      <div className="overflow-y-auto overflow-x-hidden" style={{ maxHeight }} data-scroll-area>
        <table className="w-full table-fixed border-collapse text-[0.9375rem]">
          <thead className="sticky top-0 z-10 bg-[var(--color-chrome-fill)] text-[0.8125rem] text-[var(--color-ink-muted)]">
            <tr>
              {columns.map((column) => {
                const active = sort?.key === column.key

                return (
                  <th key={column.key} scope="col" aria-sort={active ? (sort.desc ? 'descending' : 'ascending') : undefined} className={cn('px-[var(--row-px)] py-1.5 font-semibold', column.align === 'end' ? 'text-end' : 'text-start', column.hideBelow && HIDE[column.hideBelow])}>
                    {column.sort ? (
                      <button type="button" onClick={() => flip(column.key)} data-testid={`sort-${column.key}`} className="inline-flex max-w-full items-center gap-1">
                        <span className="truncate">{column.label}</span>
                        {active && (sort.desc ? <ArrowDown className="size-3.5 shrink-0" aria-hidden /> : <ArrowUp className="size-3.5 shrink-0" aria-hidden />)}
                      </button>
                    ) : <span className="block truncate">{column.label}</span>}
                  </th>
                )
              })}
            </tr>
          </thead>
          <tbody>
            {shown.map((row) => (
              <tr key={rowKey(row)} data-testid={`row-${rowKey(row)}`} {...rowAttrs?.(row)} onClick={onOpen ? () => onOpen(row) : undefined} className={cn('h-[var(--row-h)] border-t border-[var(--color-border)]', onOpen && 'cursor-pointer hover:bg-[var(--color-chrome-fill)]')}>
                {columns.map((column) => (
                  <td key={column.key} className={cn('min-w-0 truncate px-[var(--row-px)] py-1', column.align === 'end' && 'text-end tabular-nums', column.hideBelow && HIDE[column.hideBelow], column.className)}>{column.render(row)}</td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
        {shown.length === 0 && <div className="px-[var(--row-px)] py-4 text-center text-[var(--color-ink-muted)]" data-testid="smart-empty">{empty ?? '—'}</div>}
      </div>
    </div>
  )
}
