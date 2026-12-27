import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, ErrorState, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { barWidth } from '@/components/boards/boardMath'
import { BreakdownPanel } from './BreakdownPanel'
import { BreakdownCross } from './BreakdownCross'
import { useBreakdown, type BreakdownDimension, type BreakdownRow } from '@/features/breakdown'
import type { BoardFilters } from '@/features/reportBoards'
import type { Ctx } from './ReportSections'
import { formatNumber } from '@/lib/format'

const dimensionLabel = (d: BreakdownDimension, t: (k: string) => string) => d.label ?? t(`breakdown.dimension.${d.key}`)

/**
 * Any lead dimension, one board: a chip per dimension (the fixed columns and the workspace's own choice fields), and under it
 * the values as bars on one scale. Every value opens the list it counted, with the same period and filters. Leads with no value
 * are shown, last and without a link, never folded into another value.
 */
export function BreakdownTab({ filters }: { filters: BoardFilters }) {
  const { t } = useTranslation()
  const [dimension, setDimension] = useState('platform')
  const [view, setView] = useState<'one' | 'panel' | 'cross'>('one')
  const { data, isError, refetch } = useBreakdown(dimension, { date_from: filters.date_from, date_to: filters.date_to, project_id: filters.project_id, platform: filters['platform[]'] })

  if (isError) return <ErrorState onRetry={() => void refetch()} />

  if (view === 'cross') {
    return (
      <Card data-testid="breakdown-cross-card"><CardBody className="space-y-3">
        <ViewChips view={view} onChange={setView} />
        <BreakdownCross dimensions={data?.dimensions ?? [{ key: 'platform', label: null, kind: 'column' }]} filters={filters} />
      </CardBody></Card>
    )
  }

  if (view === 'panel') {
    return (
      <div className="space-y-3">
        <ViewChips view={view} onChange={setView} />
        <BreakdownPanel dimensions={data?.dimensions ?? [{ key: 'platform', label: null, kind: 'column' }]} filters={filters} />
      </div>
    )
  }

  return (
    <Card data-testid="breakdown-board"><CardBody className="space-y-3">
      <ViewChips view={view} onChange={setView} />
      <OptionChips label={t('breakdown.title')} testId="breakdown-dimension" value={dimension} onChange={setDimension}
        options={(data?.dimensions ?? [{ key: 'platform', label: null, kind: 'column' as const }]).map((d) => ({ key: d.key, label: dimensionLabel(d, t) }))} />
      {!data ? <Skeleton className="h-40" /> : <BreakdownRows rows={data.rows} dimension={dimension} />}
    </CardBody></Card>
  )
}

/** The values as bars on one scale, each a link to its list when it has one; no value is last and linkless. A `previous` count is shown beside it, a dash when absent. */
export function BreakdownRows({ rows: given, dimension }: { rows: BreakdownRow[]; dimension: string }) {
  const { t, i18n } = useTranslation()
  const num = (n: number) => formatNumber(n, i18n.language)
  const rows = [...given].sort((a, b) => Number(a.value === null) - Number(b.value === null) || Number(a.value === '__other') - Number(b.value === '__other') || (b.count ?? 0) - (a.count ?? 0))
  const top = Math.max(1, ...rows.map((r) => r.count ?? 0))

  if (rows.length === 0) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="breakdown-empty">—</p>

  return (
    <ul className="space-y-1.5" data-testid="breakdown-rows">
      {rows.map((r, i) => {
        const label = r.value === null ? t('breakdown.unset') : r.label ? r.label : r.value === '__other' ? t('breakdown.other') : dimension === 'platform' ? t(`platforms.${r.value}`, { defaultValue: r.value }) : dimension === 'budget' ? t(`breakdown.budget.${r.value}`, { defaultValue: r.value }) : dimension === 'rep_action' ? t(`breakdown.value.rep_action.${r.value}`) : dimension.startsWith('attempt_') ? t(`breakdown.value.${dimension}.${r.value}`, { defaultValue: r.value }) : r.value
        const color = dimension === 'platform' && r.value ? platformColor(r.value) : `color-mix(in srgb, var(--brand) ${Math.max(35, 100 - i * 9)}%, transparent)`
        const body = (
          <>
            <span className="flex min-w-0 items-center justify-between gap-2">
              <span className="truncate text-[0.9375rem] font-semibold" title={label}>{label}</span>
              <span className="shrink-0 tabular-nums text-[0.875rem]" dir="ltr">
                <b>{num(r.count ?? 0)}</b>
                {r.share != null && <span className="ms-1 text-[var(--color-ink-muted)]">{num(Math.round(r.share))}%</span>}
                {'previous' in r && <span className="ms-1 text-[var(--color-ink-muted)]" data-testid="breakdown-previous" title={t('breakdown.previous')}>← {r.previous == null ? '—' : num(r.previous)}</span>}
              </span>
            </span>
            <span className="mt-1 block h-2 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" dir="ltr" aria-hidden>
              <span data-chart-mark className="block h-full rounded-full" style={{ width: `${barWidth(r.count ?? 0, top, 4)}%`, background: r.value === null ? 'var(--color-ink-muted)' : color }} />
            </span>
          </>
        )

        return (
          <li key={`${r.value ?? 'none'}-${i}`}>
            {r.href ? <Link to={r.href} data-testid="breakdown-row" className="pressable block min-w-0 rounded-xl px-2 py-1.5">{body}</Link> : <div data-testid={r.value === null ? 'breakdown-row-unset' : 'breakdown-row-plain'} className="block min-w-0 rounded-xl px-2 py-1.5">{body}</div>}
          </li>
        )
      })}
    </ul>
  )
}

export function BreakdownSection({ ctx }: { ctx: Ctx }) {
  const { t } = useTranslation()
  const data = ctx.data.breakdown

  if (!data || data.rows.length === 0) return null

  return (
    <Card data-testid="shared-breakdown"><CardBody>
      <h2 className="t-card-title mb-3">{t('share.section.breakdown')}</h2>
      <BreakdownRows rows={data.rows} dimension={data.dimension} />
    </CardBody></Card>
  )
}

function ViewChips({ view, onChange }: { view: 'one' | 'panel' | 'cross'; onChange: (v: 'one' | 'panel' | 'cross') => void }) {
  const { t } = useTranslation()

  return <OptionChips label={t('breakdown.view')} testId="breakdown-view" value={view} onChange={(v) => onChange(v as 'one' | 'panel' | 'cross')} options={[{ key: 'one', label: t('breakdown.viewOne') }, { key: 'panel', label: t('breakdown.viewPanel') }, { key: 'cross', label: t('breakdown.viewCross') }]} />
}
