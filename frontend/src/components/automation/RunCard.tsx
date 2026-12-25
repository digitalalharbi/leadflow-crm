import { ArrowLeft, CheckCircle2, Circle, Clock, Mail, MessageCircle, Phone, Users, XCircle, Zap } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { BoardCard, Button } from '@/components/ui'
import { FailureReason } from '@/components/messaging/FailureReason'
import { RetryTimeline } from '@/components/automation/RetryTimeline'
import type { HistoryEntry, HistoryResult } from '@/features/automation'
import type { Tone } from '@/components/visual/tones'
import { cn } from '@/lib/cn'

const CHANNEL_ICON: Record<string, LucideIcon> = { whatsapp: MessageCircle, email: Mail, call: Phone, team: Users }

const RESULT_TONE: Record<HistoryResult, Tone> = {
  completed: 'good', recovered: 'good', waiting: 'brand', needs_human: 'warn', failed: 'bad', skipped: 'neutral',
}

export type StageKey = 'event' | 'condition' | 'action' | 'result'
export type StageState = 'done' | 'stopped' | 'pending' | 'failed' | 'unused'

/**
 * Where a run got to, read only from how it ended: the event always happened; a skipped run stopped at the condition;
 * a waiting or needs-a-person run is held at the action; a failed one broke there. Nothing is invented — a stage the
 * run never reached is drawn dim.
 */
export function runStages(result: HistoryResult): Array<{ key: StageKey; state: StageState }> {
  const reached = result !== 'skipped'

  return [
    { key: 'event', state: 'done' },
    { key: 'condition', state: reached ? 'done' : 'stopped' },
    { key: 'action', state: !reached ? 'unused' : result === 'failed' ? 'failed' : result === 'waiting' || result === 'needs_human' ? 'pending' : 'done' },
    { key: 'result', state: result === 'completed' || result === 'recovered' ? 'done' : result === 'failed' ? 'failed' : 'unused' },
  ]
}

const STAGE_ICON = { done: CheckCircle2, stopped: XCircle, pending: Clock, failed: XCircle, unused: Circle } as const
const STAGE_INK: Record<StageState, string> = {
  done: 'text-[var(--color-success)]',
  stopped: 'text-[var(--color-ink-subtle)]',
  pending: 'text-[var(--color-info)]',
  failed: 'text-[var(--color-danger)]',
  unused: 'text-[var(--color-border-strong)]',
}

/** The four stages of one run as a track: event, condition, action, result. */
export function StageTrack({ result }: { result: HistoryResult }) {
  const { t } = useTranslation()
  const stages = runStages(result)

  return (
    <ol className="flex w-full items-start" data-testid="run-stages" aria-label={t('automation.history.stages')}>
      {stages.map((stage, i) => {
        const Icon = STAGE_ICON[stage.state]

        return (
          <li key={stage.key} className="flex min-w-0 flex-1 flex-col items-center gap-0.5" data-testid={`stage-${stage.key}`} data-state={stage.state} title={`${t(`automation.history.stage.${stage.key}`)} · ${t(`automation.history.stageState.${stage.state}`)}`}>
            <div className="flex w-full items-center">
              <span aria-hidden className={cn('h-0.5 flex-1', i === 0 ? 'opacity-0' : stage.state === 'unused' ? 'bg-[var(--color-border)]' : 'bg-[var(--color-border-strong)]')} />
              <Icon className={cn('size-5 shrink-0', STAGE_INK[stage.state])} aria-hidden />
              <span aria-hidden className={cn('h-0.5 flex-1', i === stages.length - 1 ? 'opacity-0' : stages[i + 1].state === 'unused' ? 'bg-[var(--color-border)]' : 'bg-[var(--color-border-strong)]')} />
            </div>
            <span className={cn('max-w-full truncate text-[0.75rem] font-semibold', STAGE_INK[stage.state])}>{t(`automation.history.stage.${stage.key}`)}</span>
          </li>
        )
      })}
    </ol>
  )
}

/**
 * One run of a rule as a card (the board's logic): the lead and how it ended at the head, the rule and what it did
 * pointing to what changed, the stages it passed under them, the tries when it failed, and the decision at the foot.
 */
export function RunCard({
  entry, time, deciding, busy, onDecide,
}: {
  entry: HistoryEntry
  time: (iso: string | null) => string
  /** The decision being sent for this very run, so only its button spins. */
  deciding: boolean
  busy: boolean
  onDecide: (id: string, decision: 'approve' | 'ignore' | 'retry') => void
}) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const changed = entry.before || entry.after
  const action = t(`automation.action_.${entry.action}`, { defaultValue: entry.action_words })
  const tone = RESULT_TONE[entry.result]

  return (
    <BoardCard
      testId="history-row"
      tone={tone}
      icon={entry.channel ? CHANNEL_ICON[entry.channel] ?? Zap : Zap}
      title={entry.lead?.name ?? '—'}
      subtitle={entry.rule ?? undefined}
      onOpen={entry.lead ? () => navigate(`/leads/${entry.lead!.id}`) : undefined}
      badge={<span className="shrink-0 rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold" style={{ background: 'var(--color-chrome-fill)' }} data-testid={`result-${entry.result}`}>{t(`automation.result.${entry.result}`)}</span>}
      what={<span title={entry.description ?? action}>{action}</span>}
      whatIcon={Zap}
      decision={
        changed ? (
          <span className="inline-flex min-w-0 items-center gap-1 tabular-nums" dir="auto">
            {entry.before && <span className="truncate text-[var(--color-ink-subtle)]">{entry.before}</span>}
            {entry.before && <ArrowLeft className="size-3 shrink-0 ltr:rotate-180" aria-hidden />}
            <span className="truncate font-semibold" title={String(entry.after)}>{entry.after}</span>
          </span>
        ) : '—'
      }
      meta={time(entry.at)}
      foot={
        <>
          <div className="w-full basis-full" data-testid="history-stages"><StageTrack result={entry.result} /></div>
          {(entry.attempts ?? 1) > 1 && <div className="w-full basis-full" data-testid="history-attempts"><RetryTimeline entry={entry} time={time} /></div>}
          {entry.reason && <div className="w-full basis-full" data-testid="history-reason"><FailureReason {...entry.reason} /></div>}
          {(entry.can_approve || entry.can_retry) && (
            <span className="flex w-full flex-wrap gap-2" data-testid="history-decisions">
              <Button size="sm" loading={deciding} disabled={busy} onClick={() => onDecide(entry.id, entry.can_approve ? 'approve' : 'retry')} data-testid={entry.can_approve ? 'history-approve' : 'history-retry'}>
                {t(entry.can_approve ? 'automation.history.approve' : 'automation.history.retry')}
              </Button>
              <Button size="sm" variant="ghost" disabled={busy} onClick={() => onDecide(entry.id, 'ignore')} data-testid="history-ignore">
                {t('automation.history.ignore')}
              </Button>
            </span>
          )}
        </>
      }
    />
  )
}
