import { CalendarPlus, Check, Flag, HandHeart, MessageCircle, Phone } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CompactRow } from '@/components/ui/CompactRow'
import { KIND_STYLE, KIND_TONE } from '@/components/myday/DayCard'
import { cn } from '@/lib/cn'
import { telLink, whatsappLink } from '@/lib/format'
import type { DayItem, MyDayBoard } from '@/features/myDay'

const ICON = 'pressable inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink)]'

function span(minutes: number, t: (k: string, o?: Record<string, unknown>) => string): string {
  const abs = Math.abs(minutes)

  return abs < 60 ? t('myDay.min', { count: abs }) : t('myDay.hour', { count: Math.round(abs / 60) })
}

/**
 * One piece of the day as ONE row: the state mark (kind), the name, why it is here, the clock, and the tools. The day's
 * first contacts, replies, visits, broken promises and today's promises share this row, so the list reads as one queue.
 */
export function DayRow({ item, snooze, now, onDone, onOutcome, onSnooze, onCall, onVisit, onClaim, onSnoozeWhy, busy }: {
  item: DayItem
  snooze: MyDayBoard['snooze']
  now: number
  onDone: (item: DayItem) => void
  onOutcome: (item: DayItem) => void
  onSnooze: (item: DayItem, until: string) => void
  onCall: (item: DayItem, channel: 'call' | 'whatsapp') => void
  onVisit?: (item: DayItem) => void
  onClaim?: (item: DayItem) => void
  onSnoozeWhy?: (item: DayItem) => void
  busy: boolean
}) {
  const { t, i18n } = useTranslation()
  const { Icon } = KIND_STYLE[item.kind]
  const unassigned = item.kind === 'unassigned'
  const canDone = item.kind !== 'appointment' && !unassigned
  const canSnooze = item.follow_up_id !== null && (item.kind === 'overdue' || item.kind === 'today')

  const left = item.sla ? Math.round((new Date(item.sla.deadline).getTime() - now) / 60_000) : null
  const state = item.sla?.state === 'done' ? 'done' : left === null ? null : left < 0 ? 'breached' : item.sla?.state !== 'ok' || left <= 5 ? 'due_soon' : 'ok'
  const slaTip = item.sla?.kind === 'first_contact' && item.sla.target_minutes && item.sla.basis
    ? t('myDay.slaTip', { target: item.sla.target_minutes, time: new Date(item.sla.deadline).toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' }), basis: t(`myDay.slaBasis.${item.sla.basis}`) })
    : item.sla ? t(`myDay.sla.${item.sla.kind}`) : undefined
  const reason = item.kind === 'appointment' && item.appointment_at
    ? t('myDay.reason.appointment', { time: new Date(item.appointment_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) })
    : item.kind === 'overdue' && item.due_at
      ? t('myDay.reason.overdue', { span: span(Math.round((new Date(item.due_at).getTime() - now) / 60_000), t) })
      : item.kind === 'today' && item.due_at
        ? t('myDay.reason.today', { time: new Date(item.due_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) })
        : item.kind === 'reply' && item.waiting_since
          ? t('myDay.reason.reply', { span: span(Math.round((new Date(item.waiting_since).getTime() - now) / 60_000), t) })
          : unassigned && item.unassigned_reason
            ? t(`myDay.unassignedWhy.${item.unassigned_reason}`)
            : t(`myDay.reason.${item.kind}`)

  const sla = state && item.sla && state !== 'done' && left !== null ? (
    <span data-testid={`sla-${item.id}`} data-state={state} title={slaTip}
      className={cn('rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold tabular-nums',
        state === 'breached' && 'bg-[var(--color-danger)]/12 text-[var(--color-danger)]',
        state === 'due_soon' && 'bg-[var(--color-warning)]/15 text-[var(--color-warning)]',
        state === 'ok' && 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
      {left < 0 ? `−${span(left, t)}` : span(left, t)}
    </span>
  ) : null

  return (
    <CompactRow
      testId={`day-card-${item.id}`}
      title={item.name}
      subtitle={[reason, item.project?.name, item.city].filter(Boolean).join(' · ')}
      tone={KIND_TONE[item.kind]}
      icon={Icon}
      mark={t(`myDay.kind.${item.kind}`)}
      href={`/leads/${item.id}`}
      action={
        <span className="flex items-center gap-1" data-kind={item.kind}>
          {sla}
          {item.priority && <Flag className="size-4 shrink-0 text-[var(--color-danger)]" aria-label={t('myDay.priority')} />}
          {unassigned && item.can_claim && (
            <button type="button" onClick={() => onClaim?.(item)} disabled={busy} data-testid={`claim-${item.id}`} aria-label={t('myDay.claim')} title={t('myDay.claim')}
              className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3 text-[0.875rem] font-semibold text-[var(--brand-ink)]">
              <HandHeart className="size-4" aria-hidden />{t('myDay.claim')}
            </button>
          )}
          {!unassigned && (
            <>
              <a href={telLink(item.phone) ?? undefined} onClick={() => onCall(item, 'call')} aria-label={t('myDay.call')} title={t('myDay.call')} data-testid={`call-${item.id}`}
                className="pressable inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-[var(--brand)] text-[var(--brand-ink)]"><Phone className="size-4" aria-hidden /></a>
              <a href={whatsappLink(item.whatsapp, item.message?.full) ?? undefined} target="_blank" rel="noreferrer" onClick={() => onCall(item, 'whatsapp')} aria-label={t('myDay.whatsapp')} title={item.message ? t('myDay.withMessage') : t('myDay.whatsapp')} data-testid={`wa-${item.id}`}
                className={ICON}><MessageCircle className="size-4" aria-hidden /></a>
              <button type="button" onClick={() => onOutcome(item)} aria-label={t('myDay.result')} title={t('myDay.result')} data-testid={`outcome-${item.id}`} className={ICON}><Check className="size-4 opacity-60" aria-hidden /></button>
              {onVisit && (
                <button type="button" onClick={() => onVisit(item)} aria-label={t('myDay.visit')} title={t('myDay.visit')} data-testid={`visit-${item.id}`} className={cn(ICON, 'max-sm:hidden')}><CalendarPlus className="size-4" aria-hidden /></button>
              )}
            </>
          )}
          {canSnooze && (
            <span className="flex items-center gap-1 max-md:hidden" role="group" aria-label={t('myDay.snooze.label')}>
              {(['hour', 'tonight', 'tomorrow'] as const).map((key) => (
                <button key={key} type="button" onClick={() => onSnooze(item, snooze[key])} data-testid={`snooze-${key}-${item.id}`}
                  className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">{t(`myDay.snooze.${key}`)}</button>
              ))}
            </span>
          )}
          {canSnooze && (
            <button type="button" onClick={() => onSnoozeWhy?.(item)} data-testid={`snooze-why-${item.id}`}
              className="pressable rounded-full border border-[var(--color-border)] px-2 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">{t('myDay.snooze.custom')}</button>
          )}
          {canDone && (
            <button type="button" onClick={() => onDone(item)} disabled={busy} aria-label={t('myDay.done')} title={t('myDay.done')} data-testid={`done-${item.id}`}
              className="pressable inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-[var(--color-success)]/15 text-[var(--color-success)]"><Check className="size-4" aria-hidden /></button>
          )}
        </span>
      }
    />
  )
}
