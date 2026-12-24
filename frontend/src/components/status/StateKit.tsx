import type { ReactNode } from 'react'
import { AlertTriangle, CheckCircle2, CircleDashed, Hourglass, KeyRound, Pause, PlugZap, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CONN_STATES, CONN_TONE, countStates, type ConnState, type ConnTone } from '@/features/connState'
import { cn } from '@/lib/cn'
import { BoardCard } from '@/components/ui/BoardCard'
import type { Tone } from '@/components/visual/tones'

/** A connection tone, as the one card draws it: waiting reads as the brand, nothing needed as neutral. */
const BOARD_TONE: Record<ConnTone, Tone> = { good: 'good', warn: 'warn', bad: 'bad', wait: 'brand', neutral: 'neutral' }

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
  const { t } = useTranslation()
  const tone = CONN_TONE[state]

  // One card for the whole product: this only maps a connection state onto `BoardCard`'s tone, icons and test ids.
  return (
    <BoardCard
      as="li"
      tone={BOARD_TONE[tone]}
      mark={mark}
      title={title}
      subtitle={subtitle}
      badge={<StatePill state={state} />}
      active={active}
      onOpen={onOpen}
      what={happened.text}
      whatValue={happened.value}
      whatIcon={happened.icon ?? CONN_ICON[state]}
      whatTestId={testId ? `${testId}-why` : undefined}
      decision={required?.text ?? t('connState.nothingNeeded')}
      decisionIcon={required?.icon}
      decisionTestId={testId ? `${testId}-need` : undefined}
      foot={foot}
      attrs={{ 'data-state': state }}
      className={className}
      testId={testId}
    />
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
