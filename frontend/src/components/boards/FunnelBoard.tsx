import { useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowUpLeft, Filter, Gauge } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { biggestLeak, isNum, overallRate, pctChange, stepRates } from './boardMath'
import { ChangePill } from './ChangePill'
import { Hint } from './Hint'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

export interface FunnelBoardStage {
  key: string
  label: string
  count: number | null | undefined
  /** The same stage a period earlier. Present (even as null) only when the page compares: it draws a change pill, a dash when nothing was counted then. */
  previous?: number | null
  /** What reaching this stage cost, already formatted; absent when the viewer may not see cost. */
  cost?: string | null
  /** Where the stage's leads link to. */
  href?: string
  /** A page that already has tests on this figure keeps its id here. */
  valueTestId?: string
}

export interface FunnelBoardSource { key: string; label: string; color: string; count: number }

/**
 * Board one: the conversion funnel. The overall rate and the biggest leak lead, then each stage with
 * its volume, the share that went on, and its cost; source marks filter nothing on their own, they
 * say who the volume came from and let the page react through `onSourceChange`.
 */
export function FunnelBoard({ stages, sources, activeSource = '', onSourceChange, className, testId = 'funnel-board' }: {
  stages: FunnelBoardStage[]
  sources?: FunnelBoardSource[]
  activeSource?: string
  onSourceChange?: (key: string) => void
  className?: string
  testId?: string
}) {
  const { t, i18n } = useTranslation()
  const [open, setOpen] = useState<string | null>(null)
  const num = (v: number | null | undefined) => (isNum(v) ? formatNumber(v, i18n.language) : '—')
  // Bars are drawn against the first stage that has anyone: a page opened directly has views and leads and no counted click,
  // and those must still show. The rates keep the real first stage as their base, so without one they stay "—".
  const first = stages[0]?.count
  const top = stages.find((s) => isNum(s.count) && s.count > 0)?.count
  const rate = overallRate(stages)
  const steps = stepRates(stages)
  const leak = biggestLeak(stages)
  const empty = !isNum(top) || top <= 0

  return (
    <section className={cn('min-w-0 space-y-2 sm:space-y-3', className)} data-testid={testId}>
      <div className="grid grid-cols-2 gap-2">
        <div className="flex min-w-0 items-center gap-2 rounded-xl bg-[var(--brand-soft)] px-3 py-1.5 sm:py-2" data-testid="funnel-overall">
          <Gauge className="size-4 shrink-0 text-[var(--brand-text)]" aria-hidden />
          <span className="t-caption min-w-0 line-clamp-2 break-words leading-tight max-sm:hidden" title={t('boards.overall')}>{t('boards.overall')}</span>
          <Hint text={t('boards.overallHint')} />
          <span className="ms-auto text-[1.25rem] font-bold tabular-nums" dir="ltr">{rate === null ? '—' : `${rate < 10 ? rate.toFixed(1) : Math.round(rate)}%`}</span>
        </div>
        <div className="flex min-w-0 items-center gap-2 rounded-xl bg-[color-mix(in_srgb,var(--color-danger)_9%,transparent)] px-3 py-1.5 sm:py-2" data-testid="funnel-leak" title={leak ? `${stages[leak.index - 1].label} ← ${stages[leak.index].label}` : undefined}>
          <Filter className="size-4 shrink-0 text-[var(--color-danger)]" aria-hidden />
          <span className="t-caption min-w-0 line-clamp-2 break-words leading-tight max-sm:hidden" title={t('boards.leak')}>{t('boards.leak')}</span>
          <Hint text={t('boards.leakHint')} />
          {leak ? (
            <span className="ms-auto flex min-w-0 items-center gap-1.5">
              <span className="min-w-0 line-clamp-2 break-words leading-tight text-[0.875rem] font-semibold max-sm:hidden" title={`${stages[leak.index - 1].label} ← ${stages[leak.index].label}`}>{stages[leak.index - 1].label} ← {stages[leak.index].label}</span>
              <span className="shrink-0 text-[1.0625rem] font-bold tabular-nums text-[var(--color-danger)]" dir="ltr">{Math.round(leak.lostPct)}%</span>
            </span>
          ) : <span className="ms-auto font-bold" dir="ltr">—</span>}
        </div>
      </div>

      {sources && sources.length > 0 && (
        <div className="flex min-w-0 flex-wrap items-center gap-1" role="group" aria-label={t('boards.sources')} data-testid="funnel-sources">
          {sources.map((s) => (
            <button key={s.key} type="button" title={s.label} aria-pressed={activeSource === s.key} onClick={() => onSourceChange?.(activeSource === s.key ? '' : s.key)}
              className={cn('pressable inline-flex min-w-0 max-w-40 items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium', activeSource === s.key ? 'bg-[var(--color-chrome-fill-strong,var(--color-chrome-fill))] ring-1 ring-[var(--brand)]' : 'bg-[var(--color-chrome-fill)]')}>
              <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: s.color }} />
              <span className="truncate">{s.label}</span>
              <span className="tabular-nums text-[var(--color-ink-muted)]" dir="ltr">{num(s.count)}</span>
            </button>
          ))}
        </div>
      )}

      {empty ? (
        <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="funnel-empty">—</p>
      ) : (
        <ol className="space-y-0.5 sm:space-y-1.5">
          {stages.map((stage, i) => {
            const width = isNum(stage.count) ? Math.max(2, Math.min(100, (stage.count / (top as number)) * 100)) : 0
            const selected = open === stage.key
            const step = steps[i]
            const isLeak = leak?.index === i

            return (
              <li key={stage.key} data-testid={`funnel-stage-${stage.key}`} data-count={isNum(stage.count) ? stage.count : undefined}>
                <button type="button" aria-pressed={selected} onClick={() => setOpen(selected ? null : stage.key)}
                  className={cn('pressable grid w-full min-w-0 grid-cols-[minmax(0,7rem)_minmax(0,1fr)_auto] items-center gap-2 rounded-lg px-1.5 py-0.5 text-start sm:py-1 sm:grid-cols-[minmax(0,9rem)_minmax(0,1fr)_auto_auto]', selected && 'bg-[var(--color-surface-muted)]')}>
                  <span className="truncate text-[0.9375rem] font-medium" title={stage.label}>{stage.label}</span>
                  <span className="h-3 min-w-0 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
                    <span className={cn('block h-full rounded-full', isLeak && 'opacity-70')} style={{ width: `${width}%`, background: isLeak ? 'var(--color-danger)' : 'var(--brand)' }} />
                  </span>
                  <span className="text-end text-[0.9375rem] font-bold tabular-nums" dir="ltr" data-testid={stage.valueTestId ?? `funnel-${stage.key}-count`}>{num(stage.count)}{stage.previous !== undefined && <ChangePill className="ms-1.5" change={pctChange(stage.count, stage.previous)} />}</span>
                  <span className={cn('hidden w-12 text-end text-[0.8125rem] tabular-nums sm:block', isLeak ? 'font-semibold text-[var(--color-danger)]' : 'text-[var(--color-ink-muted)]')} dir="ltr">{step === null ? '' : `${Math.round(step)}%`}</span>
                </button>
                {selected && (
                  <dl className="mx-1.5 mt-1 grid grid-cols-3 gap-2 rounded-lg bg-[var(--color-surface-muted)] p-2 text-center" data-testid="funnel-detail">
                    <div className="min-w-0"><dt className="t-caption truncate">{t('boards.volume')}</dt><dd className="font-bold tabular-nums" dir="ltr">{num(stage.count)}</dd></div>
                    <div className="min-w-0"><dt className="t-caption truncate">{t('boards.ofTotal')}</dt><dd className="font-bold tabular-nums" dir="ltr">{isNum(stage.count) && isNum(first) && first > 0 ? `${Math.round((stage.count / first) * 100)}%` : '—'}</dd></div>
                    <div className="min-w-0"><dt className="t-caption truncate">{t('boards.cost')}</dt><dd className="truncate font-bold tabular-nums" dir="ltr">{stage.cost ?? '—'}</dd></div>
                    {stage.href && <Link to={stage.href} className="col-span-3 inline-flex items-center justify-center gap-1 text-[0.875rem] font-semibold text-[var(--brand-text)] hover:underline" data-testid="funnel-open"><ArrowUpLeft className="size-3.5" aria-hidden />{t('boards.open')}</Link>}
                  </dl>
                )}
              </li>
            )
          })}
        </ol>
      )}
    </section>
  )
}
