import { useEffect, useState } from 'react'
import { Timer } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { InboxSla, SlaState } from '@/features/inbox'
import { cn } from '@/lib/cn'

const TONE: Record<SlaState, string> = {
  ok: 'bg-[var(--brand-soft)] text-[var(--brand-text)]',
  due_soon: 'bg-[var(--status-warn-bg)] text-[var(--status-warn-ink)]',
  breached: 'bg-[color-mix(in_srgb,var(--color-status-lost)_14%,transparent)] text-[var(--color-status-lost)]',
}

/** Whole minutes as the largest unit that reads at a glance: minutes, hours or days. */
export function spanOf(minutes: number): { n: number; unit: 'm' | 'h' | 'd' } {
  const abs = Math.abs(minutes)
  if (abs < 60) return { n: Math.max(abs, 1), unit: 'm' }
  if (abs < 1440) return { n: Math.floor(abs / 60), unit: 'h' }
  return { n: Math.floor(abs / 1440), unit: 'd' }
}

/** What the clock reads at `now`, from the deadline the server set; the state follows the same quarter-of-the-target rule. */
export function clockAt(sla: InboxSla, now: number): { state: SlaState; minutes: number } {
  const minutes = Math.floor((new Date(sla.deadline).getTime() - now) / 60_000)
  const state: SlaState = minutes < 0 ? 'breached' : minutes <= Math.max(1, Math.floor(sla.target_minutes / 4)) ? 'due_soon' : 'ok'
  return { state, minutes }
}

/**
 * The answer clock of a conversation somebody owes a reply: time left against the team's target, or how late it is.
 * It ticks by itself; a conversation with no clock shows a dash and never a made-up zero.
 */
export function SlaClock({ sla, className }: { sla: InboxSla | null; className?: string }) {
  const { t } = useTranslation()
  const [now, setNow] = useState(() => Date.now())

  useEffect(() => {
    if (!sla) return
    const id = window.setInterval(() => setNow(Date.now()), 30_000)
    return () => window.clearInterval(id)
  }, [sla])

  if (!sla) {
    return <span className={cn('tabular text-[0.8125rem] text-[var(--color-ink-subtle)]', className)} data-testid="inbox-sla-none" aria-label={t('inbox.sla.none')} title={t('inbox.sla.none')}>—</span>
  }

  const { state, minutes } = clockAt(sla, now)
  const { n, unit } = spanOf(minutes)
  const text = t(minutes < 0 ? 'inbox.sla.late' : 'inbox.sla.left', { n, unit: t(`inbox.sla.unit_${unit}`) })

  return (
    <span
      className={cn('tabular inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold', TONE[state], className)}
      title={t('inbox.sla.hint', { n: sla.target_minutes })}
      data-testid="inbox-sla"
      data-state={state}
    >
      <Timer className="size-3.5" aria-hidden />
      {text}
    </span>
  )
}
