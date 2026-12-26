import { ArrowLeft, CircleDashed, TrendingDown, TrendingUp, Minus, UserRound } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'

/** Did the action change the thing it was for? `pending` = not run yet or too early to say; `unknown` = nothing to measure it with. */
export type ImpactStatus = 'improved' | 'unchanged' | 'worse' | 'pending' | 'unknown'

export interface DecisionAction {
  label: string
  /** Do it here. */
  onRun?: () => void
  /** Or open the place where it is done. */
  href?: string
  disabled?: boolean
}

export interface DecisionImpact {
  /** The figure before the action and after it, already formatted. Missing is shown as a dash, never as zero. */
  before?: ReactNode | null
  after?: ReactNode | null
  status: ImpactStatus
}

const IMPACT: Record<ImpactStatus, { icon: LucideIcon; tone: Tone }> = {
  improved: { icon: TrendingUp, tone: 'good' },
  unchanged: { icon: Minus, tone: 'neutral' },
  worse: { icon: TrendingDown, tone: 'bad' },
  pending: { icon: CircleDashed, tone: 'warn' },
  unknown: { icon: CircleDashed, tone: 'neutral' },
}

const SEVERITY: Record<string, Tone> = { critical: 'bad', high: 'warn', medium: 'brand', low: 'neutral' }

const present = (v: ReactNode | null | undefined) => (v === null || v === undefined || v === '' ? '—' : v)

/**
 * One decision, answered in the five questions every part of the product has to answer: what is happening, why, what
 * to do, who owns it and whether it worked. A part that can only say "what" is a report; this is the component for the
 * parts that are meant to be acted on (home, sales, inbox, automation, campaigns, integrations).
 *
 * Fixed props so other lanes can adopt it without reading it. Every field but `title` is optional and an absent one is
 * left out (owner) or drawn as a dash (impact figures): nothing is invented. The action is the whole point of the card:
 * give `onRun` or `href` and it is a real control, give neither and the card shows no button rather than a dead one.
 * `severity` colours the edge only. `compact` drops the labels for use inside a list.
 */
export function DecisionCard({ title, what, why, action, owner, impact, severity, compact = false, dense = false, testId, className }: {
  title: string
  what?: ReactNode
  why?: ReactNode
  action?: DecisionAction
  /** Who is responsible: a person's name, or a role. */
  owner?: string | null
  impact?: DecisionImpact
  severity?: 'critical' | 'high' | 'medium' | 'low'
  compact?: boolean
  /** One line for the figure and the action, one for the reason (and the owner); on a phone the reason line is only a tooltip and the owner is dropped, so a row is one line. */
  dense?: boolean
  testId?: string
  className?: string
}) {
  const { t } = useTranslation()
  const edge = severity ? TONE_INK[SEVERITY[severity]] : undefined
  const imp = impact ? IMPACT[impact.status] : null
  const ImpactIcon = imp?.icon

  const line = (key: 'what' | 'why', value: ReactNode | undefined) => value === undefined || value === null || value === '' ? null : (
    <p className="flex min-w-0 gap-2 text-[0.9375rem]" data-testid={`${testId ?? 'decision'}-${key}`}>
      {!compact && <span className="w-14 shrink-0 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">{t(`decisionCard.${key}`)}</span>}
      <span className={cn('min-w-0 flex-1', key === 'why' && 'text-[var(--color-ink-muted)]')}>{value}</span>
    </p>
  )

  const pill = dense
    ? 'pressable inline-flex size-7 shrink-0 items-center justify-center rounded-full bg-[var(--brand)] text-white disabled:opacity-50'
    : 'pressable inline-flex min-h-9 items-center gap-1.5 rounded-[var(--radius-pill)] bg-[var(--brand)] px-3.5 text-[0.9375rem] font-semibold text-white disabled:opacity-50'
  const face = (label: string) => dense
    ? <><ArrowLeft className="size-4 ltr:rotate-180" aria-hidden /><span className="sr-only">{label}</span></>
    : <>{label}<ArrowLeft className="size-4 ltr:rotate-180" aria-hidden /></>
  const control = action && (action.onRun || action.href) ? (
    action.href ? (
      <Link to={action.href} data-testid={`${testId ?? 'decision'}-action`} title={action.label} className={pill}>{face(action.label)}</Link>
    ) : (
      <button type="button" disabled={action.disabled} onClick={action.onRun} data-testid={`${testId ?? 'decision'}-action`} title={action.label} className={pill}>{face(action.label)}</button>
    )
  ) : null

  if (dense) {
    return (
      <article
        data-testid={testId ?? 'decision-card'}
        data-severity={severity}
        title={typeof why === 'string' ? why : undefined}
        className={cn('flex min-w-0 flex-col gap-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] px-3 py-1 shadow-[var(--shadow-card)]', className)}
        style={edge ? { boxShadow: `inset 3px 0 0 ${edge}, var(--shadow-card)` } : undefined}
      >
        <header className="flex min-w-0 items-center gap-2">
          <h3 className="min-w-0 flex-1 truncate text-[0.9375rem] font-semibold" title={title}>{title}</h3>
          {what !== undefined && what !== null && what !== '' && <span className="shrink-0 text-[1.0625rem]" data-testid={`${testId ?? 'decision'}-what`}>{what}</span>}
          {control}
        </header>
        <p className="flex min-w-0 items-center gap-2 text-[0.8125rem] text-[var(--color-ink-muted)]">
          {why && <span className="min-w-0 flex-1 truncate max-sm:hidden" title={typeof why === 'string' ? why : undefined} data-testid={`${testId ?? 'decision'}-why`}>{why}</span>}
          {owner && <span data-testid={`${testId ?? 'decision'}-owner`} title={t('decisionCard.owner')} className="inline-flex max-w-[45%] shrink-0 items-center gap-1 max-sm:hidden"><UserRound className="size-3.5 shrink-0" aria-hidden /><span className="truncate" title={owner}>{owner}</span></span>}
          {imp && ImpactIcon && impact && (
            <span data-testid={`${testId ?? 'decision'}-impact`} data-status={impact.status} title={t(`decisionCard.impact.${impact.status}`)} className="inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 font-medium" style={{ background: TONE_TINT[imp.tone], color: TONE_INK[imp.tone] }}>
              <ImpactIcon className="size-3.5 shrink-0" aria-hidden />
              <span className="tabular-nums" dir="ltr">{present(impact.before)} → {present(impact.after)}</span>
              <span className="sr-only">{t(`decisionCard.impact.${impact.status}`)}</span>
            </span>
          )}
        </p>
      </article>
    )
  }

  return (
    <article
      data-testid={testId ?? 'decision-card'}
      data-severity={severity}
      className={cn('flex min-w-0 flex-col gap-1.5 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]', className)}
      style={edge ? { boxShadow: `inset 3px 0 0 ${edge}, var(--shadow-card)` } : undefined}
    >
      <header className="flex min-w-0 items-center gap-2">
        <h3 className="min-w-0 flex-1 truncate text-[1rem] font-semibold" title={title}>{title}</h3>
        {owner && (
          <span data-testid={`${testId ?? 'decision'}-owner`} title={t('decisionCard.owner')} className="inline-flex max-w-[45%] shrink-0 items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem]">
            <UserRound className="size-3.5 shrink-0" aria-hidden /><span className="truncate" title={owner}>{owner}</span>
          </span>
        )}
      </header>

      {line('what', what)}
      {line('why', why)}

      {(control || imp) && (
        <footer className="mt-0.5 flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
          {control}
          {imp && ImpactIcon && impact && (
            <span
              data-testid={`${testId ?? 'decision'}-impact`}
              data-status={impact.status}
              title={t(`decisionCard.impact.${impact.status}`)}
              className="inline-flex min-w-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium"
              style={{ background: TONE_TINT[imp.tone], color: TONE_INK[imp.tone] }}
            >
              <ImpactIcon className="size-4 shrink-0" aria-hidden />
              <span className="tabular-nums" dir="ltr">{present(impact.before)} → {present(impact.after)}</span>
              <span className="sr-only">{t(`decisionCard.impact.${impact.status}`)}</span>
            </span>
          )}
        </footer>
      )}
    </article>
  )
}
