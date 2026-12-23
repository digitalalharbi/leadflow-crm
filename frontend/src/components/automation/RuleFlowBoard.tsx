import { ArrowLeft, ArrowRightLeft, Bell, CheckCircle2, Clock, Eye, FileText, Filter, Gauge, ListChecks, Mail, MessageCircle, Octagon, ShieldCheck, StickyNote, Tag, TrendingUp, UserCheck, XCircle, Zap } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { describeCondition } from '@/components/automation/RuleFlow'
import { isGroup, type DryRun, type RuleAction, type RuleConditionItem } from '@/features/automation'
import { cn } from '@/lib/cn'

export const ACTION_ICON: Record<string, LucideIcon> = {
  assign: UserCheck, change_stage: ArrowRightLeft, adjust_score: TrendingUp, add_tag: Tag, remove_tag: Tag, create_task: ListChecks,
  escalate_sla: Bell, schedule_follow_up: ListChecks, add_note: StickyNote, notify: Bell, stop_follow_ups: Octagon,
  send_whatsapp: MessageCircle, send_email: Mail, share_file: FileText,
}

export interface BoardRule {
  trigger: string
  conditions: RuleConditionItem[]
  condition_match?: string
  actions: RuleAction[]
  else_actions?: RuleAction[]
  mode?: 'auto' | 'recommend' | 'monitor'
  daily_action_cap?: number | null
  cap_today?: { cap: number; used: number; left: number } | null
}

const TONE = {
  ok: 'text-[var(--color-success)]',
  bad: 'text-[var(--color-danger)]',
  hold: 'text-[var(--color-warning)]',
  mute: 'text-[var(--color-ink-subtle)]',
} as const

function Stage({ icon: Icon, title, tone, children, testId }: { icon: LucideIcon; title: string; tone: 'trigger' | 'condition' | 'action'; children: React.ReactNode; testId?: string }) {
  const head = {
    trigger: 'bg-[var(--brand)] text-[var(--brand-contrast)]',
    condition: 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-warning)]',
    action: 'bg-[var(--brand-soft)] text-[var(--brand)]',
  }[tone]

  return (
    <section className="flex min-w-0 flex-1 flex-col gap-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid={testId}>
      <header className="flex items-center gap-2">
        <span className={cn('inline-flex size-7 shrink-0 items-center justify-center rounded-full', head)}><Icon className="size-4" aria-hidden /></span>
        <h4 className="truncate text-[0.9375rem] font-bold">{title}</h4>
      </header>
      <div className="flex min-w-0 flex-col gap-1.5">{children}</div>
    </section>
  )
}

function Connector() {
  return <ArrowLeft className="mx-auto size-5 shrink-0 rotate-[-90deg] self-center text-[var(--color-ink-subtle)] lg:rotate-0 ltr:lg:rotate-180" aria-hidden />
}

/**
 * A rule as three cards joined by arrows: what sets it off, what must hold, what it does. With a dry run on
 * one lead, each condition wears a tick or a cross and each action says what would happen to it, so "why
 * did / didn't it fire" is read off the picture. Names are clipped with the full text on hover.
 */
export function RuleFlowBoard({ rule, run, testId = 'rule-board' }: { rule: BoardRule; run?: DryRun; testId?: string }) {
  const { t } = useTranslation()
  const mode = rule.mode ?? 'auto'
  const cap = run?.cap ?? (rule.cap_today ? { ...rule.cap_today, reached: rule.cap_today.left === 0 } : null)

  const actionRow = (action: RuleAction, index: number, step?: DryRun['steps'][number], key = 'a') => {
    const Icon = ACTION_ICON[action.type] ?? Zap
    const delay = typeof action.delay_minutes === 'number' && action.delay_minutes > 0 ? action.delay_minutes : 0
    const effect = step && (step.held ? 'held' : step.effect)
    const EffectIcon = effect === 'held' ? XCircle : effect === 'run' ? CheckCircle2 : effect === 'wait' ? Clock : effect === 'log_only' ? Eye : effect === 'ask_owner' ? UserCheck : null

    return (
      <div key={`${key}-${index}`} className="flex min-w-0 items-center gap-2 rounded-lg bg-[var(--color-surface-muted)] px-2 py-1.5" data-testid={`${testId}-action-${key}-${index}`} data-effect={effect ?? undefined}>
        <Icon className="size-4 shrink-0 text-[var(--brand)]" aria-hidden />
        <span className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium" title={step?.text ?? t(`automation.action_.${action.type}`, { defaultValue: action.type })}>
          {t(`automation.action_.${action.type}`, { defaultValue: action.type })}
        </span>
        {delay > 0 && (
          <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-1.5 py-0.5 text-[0.75rem] text-[var(--color-ink-muted)]" title={t('automation.board.wait')}>
            <Clock className="size-3" aria-hidden />{t(`automation.delay_.${delay}`, { defaultValue: `${delay}m` })}
          </span>
        )}
        {EffectIcon && (
          <span
            className={cn('inline-flex shrink-0', effect === 'held' ? TONE.hold : effect === 'run' ? TONE.ok : TONE.mute)}
            title={effect === 'held' ? (step?.held?.reason ?? t('automation.board.held')) : t(`automation.board.effect.${effect}`)}
            data-testid={`${testId}-effect-${key}-${index}`}
          >
            <EffectIcon className="size-4" aria-hidden /><span className="sr-only">{effect === 'held' ? (step?.held?.reason ?? t('automation.board.held')) : t(`automation.board.effect.${effect}`)}</span>
          </span>
        )}
      </div>
    )
  }

  const steps = run?.steps ?? []
  const thenSteps = run && run.branch === 'then' ? steps : []
  const elseSteps = run && run.branch === 'else' ? steps : []
  const elseActions = rule.else_actions ?? []

  return (
    <div className="space-y-2" data-testid={testId}>
      <div className="flex flex-col gap-1 lg:flex-row lg:items-stretch lg:gap-2">
        <Stage icon={Zap} title={t(`automation.trigger.${rule.trigger}`)} tone="trigger" testId={`${testId}-trigger`}>
          <span className="t-caption">{t('automation.step.trigger')}</span>
        </Stage>
        <Connector />
        <Stage icon={Filter} title={t('automation.board.conditions')} tone="condition" testId={`${testId}-conditions`}>
          {rule.conditions.length === 0 ? (
            <span className="t-caption">{t('automation.board.always')}</span>
          ) : (
            <>
              {rule.conditions.length > 1 && (
                <span className="w-fit rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--color-ink-muted)]">
                  {t(`automation.board.match_${rule.condition_match === 'any' ? 'any' : 'all'}`)}
                </span>
              )}
              {rule.conditions.map((item, index) => {
                const verdict = run?.conditions[index]
                const text = isGroup(item) ? t('automation.flow.group', { count: item.conditions.length }) : describeCondition(t, item)
                const Mark = verdict ? (verdict.passed ? CheckCircle2 : XCircle) : Filter

                return (
                  <div key={index} className="flex min-w-0 items-center gap-2 rounded-lg bg-[var(--color-surface-muted)] px-2 py-1.5" data-testid={`${testId}-condition-${index}`} data-passed={verdict ? String(verdict.passed) : undefined}>
                    <Mark className={cn('size-4 shrink-0', verdict ? (verdict.passed ? TONE.ok : TONE.bad) : 'text-[var(--color-warning)]')} aria-hidden />
                    <span className="min-w-0 flex-1 truncate text-[0.9375rem]" title={isGroup(item) ? item.conditions.map((c) => describeCondition(t, c)).join(' · ') : text}>{text}</span>
                    {verdict && <span className="sr-only">{t(verdict.passed ? 'automation.board.passed' : 'automation.board.failed')}</span>}
                  </div>
                )
              })}
            </>
          )}
        </Stage>
        <Connector />
        <Stage icon={Zap} title={t('automation.board.actions')} tone="action" testId={`${testId}-actions`}>
          {run && run.branch === 'none' && <span className="t-caption" data-testid={`${testId}-nothing`}>{t('automation.board.nothingRuns')}</span>}
          {rule.actions.map((action, i) => actionRow(action, i, thenSteps[i], 'a'))}
          {elseActions.length > 0 && (
            <>
              <span className="mt-1 w-fit rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--color-ink-muted)]">{t('automation.board.else')}</span>
              {elseActions.map((action, i) => actionRow(action, i, elseSteps[i], 'e'))}
            </>
          )}
        </Stage>
      </div>

      <div className="flex flex-wrap items-center gap-1.5" data-testid={`${testId}-meta`}>
        <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={t(`automation.modeHint.${mode}`)}>{t(`automation.mode.${mode}`)}</span>
        {cap && cap.cap !== null && (
          <span
            className={cn('inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium', cap.reached ? 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-warning)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
            title={t('automation.cap.today', { used: cap.used, cap: cap.cap })}
            data-testid={`${testId}-cap`}
          >
            <Gauge className="size-3.5" aria-hidden />
            <span className="tabular-nums">{cap.used}/{cap.cap}</span>
            <span aria-hidden className="relative h-1.5 w-10 overflow-hidden rounded-full bg-[var(--color-border)]"><span className="absolute inset-y-0 start-0 rounded-full bg-current" style={{ width: `${Math.min(100, Math.round((cap.used / Math.max(1, cap.cap)) * 100))}%` }} /></span>
          </span>
        )}
        {run && (
          <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] text-[var(--color-ink-muted)]" title={t('automation.board.sendsNothing')}>
            <ShieldCheck className="size-3.5" aria-hidden /><span className="sr-only">{t('automation.board.sendsNothing')}</span>
          </span>
        )}
      </div>
    </div>
  )
}
