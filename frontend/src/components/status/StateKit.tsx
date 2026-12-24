import type { ReactNode } from 'react'
import { AlertTriangle, ArrowLeft, CheckCircle2, CircleDashed, Hourglass, KeyRound, Pause, PlugZap, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CONN_STATES, CONN_TONE, countStates, type ConnState, type ConnTone } from '@/features/connState'
import { cn } from '@/lib/cn'

export const CONN_COLOR: Record<ConnTone, string> = {
  good: 'var(--color-success)',
  warn: 'var(--color-warning)',
  bad: 'var(--color-danger)',
  wait: 'var(--color-info)',
  neutral: 'var(--color-ink-subtle)',
}

export const CONN_ICON: Record<ConnState, LucideIcon> = {
  connected: CheckCircle2,
  awaiting_credentials: KeyRound,
  awaiting_provider_approval: Hourglass,
  reconnect: PlugZap,
  error: AlertTriangle,
  idle: CircleDashed,
  paused: Pause,
}

const tint = (tone: ConnTone, share = 12) => `color-mix(in srgb, ${CONN_COLOR[tone]} ${share}%, transparent)`

/** The state as a pill: its icon, its colour and one word. The same pill on the owner's console and in a workspace. */
export function StatePill({ state, className, testId }: { state: ConnState; className?: string; testId?: string }) {
  const { t } = useTranslation()
  const tone = CONN_TONE[state]
  const Icon = CONN_ICON[state]

  return (
    <span
      className={cn('inline-flex max-w-full items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-0.5 text-[0.8125rem] font-semibold', className)}
      style={{ background: tint(tone, 14), color: CONN_COLOR[tone] }}
      data-state={state}
      data-testid={testId}
    >
      <Icon className="size-3.5 shrink-0" aria-hidden />
      <span className="truncate">{t(`connState.${state}`)}</span>
    </span>
  )
}

/**
 * One card for anything that can be connected: head (mark, name, state), a drawn "what happened" box, an arrow, the
 * "required" box in the state's colour, and the one action at the foot. It is the automation board's card logic; the
 * platform console's provider apps and a workspace's channels use it, so a state reads the same on both sides.
 */
export function StateFlowCard({
  state, mark, title, subtitle, happened, required, foot, active = false, onOpen, className, testId,
}: {
  state: ConnState
  mark: ReactNode
  title: string
  subtitle?: string
  /** What happened, in one short line, with an optional second value (a count, a time). */
  happened: { icon?: LucideIcon; text: string; value?: string }
  /** What is required, or what is decided; absent for a connection that needs nothing. */
  required?: { icon?: LucideIcon; text: string }
  foot?: ReactNode
  active?: boolean
  onOpen?: () => void
  className?: string
  testId?: string
}) {
  const tone = CONN_TONE[state]
  const color = CONN_COLOR[tone]
  const HappenedIcon = happened.icon ?? CONN_ICON[state]
  const NeedIcon = required?.icon
  const { t } = useTranslation()

  return (
    <li
      className={cn('flex min-w-0 flex-col gap-2.5 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)] ring-1', active ? 'ring-[var(--brand)]' : 'ring-transparent', className)}
      data-state={state}
      data-testid={testId}
    >
      <header className="flex min-w-0 items-center gap-2.5">
        <span className="shrink-0">{mark}</span>
        <div className="min-w-0 flex-1">
          {onOpen ? (
            <button type="button" onClick={onOpen} className="pressable block max-w-full truncate text-start text-[1rem] font-bold hover:underline" title={title}>{title}</button>
          ) : (
            <h3 className="truncate text-[1rem] font-bold" title={title}>{title}</h3>
          )}
          {subtitle && <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={subtitle}>{subtitle}</p>}
        </div>
        <StatePill state={state} />
      </header>

      <div className="grid flex-1 grid-cols-1 items-stretch gap-1.5 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]">
        <div className="flex min-w-0 items-center gap-2 rounded-xl bg-[var(--color-surface-muted)] p-2.5" data-testid={testId ? `${testId}-why` : undefined}>
          <HappenedIcon className="size-4 shrink-0" style={{ color }} aria-hidden />
          <span className="min-w-0 flex-1 truncate text-[0.9375rem] font-semibold" title={happened.text}>{happened.text}</span>
          {happened.value && <span className="shrink-0 text-[0.9375rem] font-bold tabular-nums" dir="ltr">{happened.value}</span>}
        </div>

        <ArrowLeft className="mx-auto size-5 shrink-0 rotate-[-90deg] self-center text-[var(--color-ink-subtle)] sm:rotate-0 ltr:sm:rotate-180" aria-hidden />

        <div
          className="flex min-w-0 items-center gap-2 rounded-xl p-2.5"
          style={{ background: tint(tone, 12) }}
          data-testid={testId ? `${testId}-need` : undefined}
        >
          {NeedIcon && <NeedIcon className="size-4 shrink-0" style={{ color }} aria-hidden />}
          <span className="min-w-0 flex-1 truncate text-[0.9375rem] font-semibold" style={{ color }} title={required?.text ?? t('connState.nothingNeeded')}>
            {required?.text ?? t('connState.nothingNeeded')}
          </span>
        </div>
      </div>

      {foot && <footer className="flex min-w-0 flex-wrap items-center gap-1.5">{foot}</footer>}
    </li>
  )
}

/**
 * Where every connection stands, in one ribbon: a segment per state in proportion, each with its count, and pressing a
 * state keeps only those. The same ribbon heads the owner's provider apps and a workspace's integrations.
 */
export function StateRibbon({ states, value, onChange, className, testId = 'state-ribbon' }: {
  states: ConnState[]
  value: ConnState | ''
  onChange: (next: ConnState | '') => void
  className?: string
  testId?: string
}) {
  const { t } = useTranslation()
  const rows = countStates(states)

  if (rows.length === 0) return null

  return (
    <div className={cn('min-w-0 space-y-1.5 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2.5 shadow-[var(--shadow-card)]', className)} data-testid={testId}>
      <div className="flex h-2 w-full gap-0.5 overflow-hidden rounded-full" role="img" aria-label={t('connState.ribbon')}>
        {rows.map((row) => <span key={row.state} style={{ flex: row.count, background: CONN_COLOR[CONN_TONE[row.state]] }} />)}
      </div>
      <div role="group" aria-label={t('connState.ribbon')} className="flex min-w-0 flex-wrap gap-1">
        {CONN_STATES.filter((s) => rows.some((r) => r.state === s)).map((state) => {
          const count = rows.find((r) => r.state === state)?.count ?? 0
          const Icon = CONN_ICON[state]
          const on = value === state

          return (
            <button
              key={state}
              type="button"
              aria-pressed={on}
              data-testid={`${testId}-${state}`}
              onClick={() => onChange(on ? '' : state)}
              className="pressable inline-flex min-w-0 max-w-full items-center gap-1 rounded-full px-2.5 py-1 text-[0.8125rem] font-semibold"
              style={on ? { background: CONN_COLOR[CONN_TONE[state]], color: 'var(--color-surface)' } : { background: tint(CONN_TONE[state], 12), color: CONN_COLOR[CONN_TONE[state]] }}
            >
              <Icon className="size-3.5 shrink-0" aria-hidden />
              <span className="truncate">{t(`connState.${state}`)}</span>
              <span className="tabular-nums" dir="ltr">{count}</span>
            </button>
          )
        })}
      </div>
    </div>
  )
}
