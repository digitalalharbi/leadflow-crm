import { CheckCircle2, Circle, Clock, Filter, GitBranch, Workflow, Zap } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

export type RuleStepKey = 'event' | 'condition' | 'action' | 'wait'
export type RuleStepState = 'done' | 'todo' | 'optional'

/** What the draft has so far, read from its own fields: nothing is guessed. */
export function ruleStepStates(draft: { conditions: number; actions: number; delayed: number; elseActions: number; scheduled: boolean }): Record<RuleStepKey, { state: RuleStepState; count: number }> {
  return {
    event: { state: 'done', count: 1 },
    condition: { state: draft.conditions > 0 ? 'done' : draft.scheduled ? 'todo' : 'optional', count: draft.conditions },
    action: { state: draft.actions > 0 ? 'done' : 'todo', count: draft.actions },
    wait: { state: draft.delayed + draft.elseActions > 0 ? 'done' : 'optional', count: draft.delayed + draft.elseActions },
  }
}

const ICON: Record<RuleStepKey, LucideIcon> = { event: Zap, condition: Filter, action: Workflow, wait: GitBranch }

/**
 * The rule as four named steps — event, condition, action, wait or otherwise — each showing whether the draft has it
 * and how many, and each a jump to its section. Nothing is sent from here; it only reads the draft.
 */
export function RuleStepRail({ draft, onJump, active }: { draft: Parameters<typeof ruleStepStates>[0]; onJump: (key: RuleStepKey) => void; active?: RuleStepKey }) {
  const { t } = useTranslation()
  const states = ruleStepStates(draft)
  const keys = Object.keys(states) as RuleStepKey[]

  return (
    <ol className="flex w-full items-stretch gap-1" data-testid="rule-steps" aria-label={t('automation.rail.label')}>
      {keys.map((key, i) => {
        const { state, count } = states[key]
        const Icon = ICON[key]
        const Mark = state === 'done' ? CheckCircle2 : key === 'wait' ? Clock : Circle

        return (
          <li key={key} className="min-w-0 flex-1">
            <button
              type="button"
              onClick={() => onJump(key)}
              data-testid={`rule-step-${key}`}
              data-state={state}
              aria-current={active === key ? 'step' : undefined}
              title={t(`automation.rail.${key}`)}
              className={cn(
                'pressable flex h-full w-full min-w-0 flex-col items-center gap-0.5 rounded-[var(--radius-control)] px-1.5 py-1.5 text-center',
                active === key && 'ring-2 ring-[var(--brand)]',
                state === 'done' ? 'bg-[var(--brand-soft)] text-[var(--brand-text)]' : state === 'todo' ? 'bg-[var(--status-warn-bg)] text-[var(--status-warn-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
              )}
            >
              <span className="flex items-center gap-1">
                <span className="tabular-nums text-[0.75rem] font-bold" aria-hidden>{i + 1}</span>
                <Icon className="size-4 shrink-0" aria-hidden />
                <Mark className="size-3.5 shrink-0" aria-hidden />
              </span>
              <span className="max-w-full truncate text-[0.8125rem] font-semibold">{t(`automation.rail.${key}`)}</span>
              <span className="tabular-nums text-[0.75rem]" dir="ltr">{state === 'optional' && count === 0 ? '—' : count}</span>
            </button>
          </li>
        )
      })}
    </ol>
  )
}
