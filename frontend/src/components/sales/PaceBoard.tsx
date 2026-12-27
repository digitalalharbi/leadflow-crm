import { useQuery } from '@tanstack/react-query'
import { Gauge, Users } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { OptionChips } from '@/components/boards/FilterChips'
import { Card } from '@/components/ui'
import { fetchSalesPace, type PaceCell, type PaceRow } from '@/features/workspace360'
import { formatNumber } from '@/lib/formatNumber'
import { isExternal } from '@/lib/permissions'
import { useAuth } from '@/stores/auth'

/**
 * What each person and team did today or this week, with the won count beside what the month's goal asks of those days.
 * Every number is a link to the list it counts (the server counts it from that list's own query), a person with no goal shows no
 * verdict, and a rep gets only their own row. One board, switched by chips: no table.
 */
export function PaceBoard() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const external = isExternal(user)
  const [window, setWindow] = useState<'day' | 'week'>('day')
  const pace = useQuery({ queryKey: ['sales-pace', window], queryFn: () => fetchSalesPace(window), enabled: !external })
  const rows = pace.data?.rows ?? []

  if (external || (pace.isSuccess && rows.length === 0)) return null

  return (
    <Card className="mb-4" data-testid="sales-pace">
      <div className="flex flex-wrap items-center justify-between gap-2 px-3 pt-3">
        <div className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><Gauge className="size-4 text-[var(--brand)]" aria-hidden />{t('salesPace.title')}</div>
        <OptionChips label={t('salesPace.title')} testId="pace-window" value={window} onChange={(k) => setWindow(k === 'week' ? 'week' : 'day')} options={[{ key: 'day', label: t('salesPace.day') }, { key: 'week', label: t('salesPace.week') }]} />
      </div>
      <ul className="grid gap-2 p-3 sm:grid-cols-2 xl:grid-cols-3" data-testid="pace-rows">
        {rows.map((r) => <PaceCard key={`${r.kind}-${r.id}`} row={r} />)}
      </ul>
    </Card>
  )
}

function Figure({ cell, label, id }: { cell: PaceCell; label: string; id: string }) {
  const body = (
    <>
      <span className="block text-[1rem] font-bold tabular-nums" dir="ltr">{formatNumber(cell.count)}</span>
      <span className="block truncate text-[0.75rem] text-[var(--color-ink-muted)]" title={label}>{label}</span>
    </>
  )

  return cell.href
    ? <Link to={cell.href} data-testid={id} className="pressable min-w-0 rounded-lg px-1.5 py-1 text-center hover:bg-[var(--color-chrome-fill)]">{body}</Link>
    : <span data-testid={id} className="min-w-0 px-1.5 py-1 text-center">{body}</span>
}

function PaceCard({ row }: { row: PaceRow }) {
  const { t } = useTranslation()
  const expected = row.expected_won
  const fill = expected && expected > 0 ? Math.min(100, Math.round((row.won.count / expected) * 100)) : null
  const tone = row.pace === 'behind' ? 'var(--color-danger, #c0392b)' : 'var(--brand)'

  return (
    <li className="min-w-0 rounded-xl border border-[var(--color-border)] p-2" data-testid={`pace-${row.id}`}>
      <div className="flex items-center gap-1.5">
        {row.kind === 'team' && <Users className="size-3.5 shrink-0 text-[var(--color-ink-muted)]" aria-label={t('salesPace.team')} />}
        <span className="min-w-0 truncate text-[0.9375rem] font-semibold" title={row.name}>{row.name}</span>
        {row.pace && <span className="ms-auto shrink-0 rounded-full px-2 text-[0.75rem] font-medium" style={{ color: tone }} data-testid={`pace-${row.id}-verdict`}>{row.pace === 'behind' ? t('salesPace.behind') : t('salesPace.ahead')}</span>}
      </div>
      <div className="mt-1 grid grid-cols-4 gap-1">
        <Figure cell={row.received} label={t('salesPace.received')} id={`pace-${row.id}-received`} />
        <Figure cell={row.attempted} label={t('salesPace.attempted')} id={`pace-${row.id}-attempted`} />
        <Figure cell={row.reached} label={t('salesPace.reached')} id={`pace-${row.id}-reached`} />
        <Figure cell={row.won} label={t('salesPace.won')} id={`pace-${row.id}-won`} />
      </div>
      {fill !== null && expected !== null && (
        <div className="mt-1.5 flex items-center gap-2" title={t('salesPace.expected', { n: formatNumber(expected) })}>
          <span className="h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden><span className="block h-full" style={{ width: `${fill}%`, background: tone }} /></span>
          <span className="shrink-0 text-[0.75rem] tabular-nums text-[var(--color-ink-muted)]" dir="ltr">{formatNumber(row.won.count)}/{formatNumber(expected)}</span>
        </div>
      )}
    </li>
  )
}
