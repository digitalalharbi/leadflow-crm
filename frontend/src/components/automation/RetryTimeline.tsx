import { CheckCircle2, Circle, Clock, XCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { MAX_ATTEMPTS, type HistoryEntry } from '@/features/automation'
import { cn } from '@/lib/cn'

type NodeState = 'failed' | 'ok' | 'pending' | 'unused'

/**
 * Every try of a step as a track: failed tries in red with their time and why, the try that is waiting
 * (with the moment it is due) or the one that finally went through, and the tries it did not need left
 * dim. Replaces a "try 2 of 4" label with the whole story at a glance.
 */
export function RetryTimeline({ entry, time }: { entry: HistoryEntry; time: (iso: string | null) => string }) {
  const { t } = useTranslation()
  const attempts = Math.max(1, entry.attempts ?? 1)
  const trail = entry.attempt_trail ?? []

  const nodes = Array.from({ length: MAX_ATTEMPTS }, (_, i) => {
    const n = i + 1
    const past = trail.find((a) => a.attempt === n)
    let state: NodeState = 'unused'
    let at: string | null = null
    let group: string | null = null

    if (n < attempts) {
      state = 'failed'
      at = past?.at ?? null
      group = past?.group ?? null
    } else if (n === attempts) {
      if (entry.result === 'waiting') {
        state = 'pending'
        at = entry.next_retry_at ?? null
      } else if (entry.result === 'completed' || entry.result === 'recovered') {
        state = 'ok'
        at = entry.at
      } else {
        state = 'failed'
        at = entry.at
        // What the server stored, or what it read from the failure text when nothing was stored.
        group = entry.failure_group ?? entry.reason?.group ?? null
      }
    }

    return { n, state, at, group }
  })

  const ICON = { failed: XCircle, ok: CheckCircle2, pending: Clock, unused: Circle } as const
  const TONE: Record<NodeState, string> = {
    failed: 'text-[var(--color-danger)]',
    ok: 'text-[var(--color-success)]',
    pending: 'text-[var(--color-info)]',
    unused: 'text-[var(--color-border-strong)]',
  }

  return (
    <ol className="flex w-full items-start" data-testid="retry-timeline" aria-label={t('automation.history.tries', { n: attempts, max: MAX_ATTEMPTS })}>
      {nodes.map((node, i) => {
        const Icon = ICON[node.state]
        const why = node.group ? t(`messaging.reason.${node.group}`, { defaultValue: node.group }) : null
        const title = [t(`automation.history.try_${node.state}`, { n: node.n }), node.at ? time(node.at) : null, why, node.state === 'failed' && node.n === attempts ? entry.description : null].filter(Boolean).join(' · ')

        return (
          <li key={node.n} className="flex min-w-0 flex-1 flex-col items-center gap-0.5" data-testid={`retry-node-${node.n}`} data-state={node.state} title={title}>
            <div className="flex w-full items-center">
              <span aria-hidden className={cn('h-0.5 flex-1', i === 0 ? 'opacity-0' : node.state === 'unused' ? 'bg-[var(--color-border)]' : 'bg-[var(--color-border-strong)]')} />
              <Icon className={cn('size-5 shrink-0', TONE[node.state])} aria-hidden />
              <span aria-hidden className={cn('h-0.5 flex-1', i === nodes.length - 1 ? 'opacity-0' : nodes[i + 1].state === 'unused' ? 'bg-[var(--color-border)]' : 'bg-[var(--color-border-strong)]')} />
            </div>
            <span className={cn('tabular-nums text-[0.75rem] font-semibold', TONE[node.state])}>{node.n}</span>
            {node.at && <span className="max-w-full truncate text-[0.6875rem] text-[var(--color-ink-subtle)]" dir="auto">{time(node.at)}</span>}
            {why && <span className="max-w-full truncate text-[0.6875rem] text-[var(--color-ink-muted)]" title={String(why)}>{why}</span>}
          </li>
        )
      })}
    </ol>
  )
}
