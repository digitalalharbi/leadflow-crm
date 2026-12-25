import { useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlarmClockOff, CalendarCheck, CalendarPlus, CalendarClock, Check, Flag, HandHeart, MessageCircle, MessagesSquare, Phone, Rocket, TimerReset, Zap } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { BoardCard } from '@/components/ui/BoardCard'
import type { Tone } from '@/components/visual/tones'
import { telLink, whatsappLink } from '@/lib/format'
import type { DayItem, DayKind, MyDayBoard } from '@/features/myDay'

/** One colour per kind, from the product's own status colours: a red that means "late" never turns brand-coloured. */
export const KIND_STYLE: Record<DayKind, { Icon: LucideIcon; color: string }> = {
  sla_breached: { Icon: AlarmClockOff, color: 'var(--color-danger)' },
  ready: { Icon: Rocket, color: 'var(--color-success)' },
  unassigned: { Icon: HandHeart, color: 'var(--color-warning)' },
  first_contact: { Icon: Zap, color: 'var(--color-warning)' },
  reply: { Icon: MessagesSquare, color: 'var(--brand)' },
  appointment: { Icon: CalendarCheck, color: 'var(--color-success)' },
  overdue: { Icon: TimerReset, color: 'var(--color-danger)' },
  today: { Icon: CalendarClock, color: 'var(--color-ink-muted)' },
}

/** The tone of each kind: late is red, a running clock is amber, the rest are brand or calm. */
export const KIND_TONE: Record<DayKind, Tone> = {
  sla_breached: 'bad', first_contact: 'warn', reply: 'brand', ready: 'good', appointment: 'good', overdue: 'bad', today: 'neutral', unassigned: 'warn',
}

const SWIPE = 96

/** "٥ د" or "٣ س": the clock a person reads at a glance. A negative value is time already past. */
function span(minutes: number, t: (k: string, o?: Record<string, unknown>) => string): string {
  const abs = Math.abs(minutes)

  return abs < 60 ? t('myDay.min', { count: abs }) : t('myDay.hour', { count: Math.round(abs / 60) })
}

export function DayCard({ item, snooze, now, onDone, onOutcome, onSnooze, onCall, onVisit, onClaim, onSnoozeWhy, busy }: {
  item: DayItem
  snooze: MyDayBoard['snooze']
  /** Epoch ms; the page ticks it once a minute so every countdown moves together. */
  now: number
  onDone: (item: DayItem) => void
  onOutcome: (item: DayItem) => void
  onSnooze: (item: DayItem, until: string) => void
  onCall: (item: DayItem, channel: 'call' | 'whatsapp') => void
  /** Book a visit for this lead without leaving the day. */
  onVisit?: (item: DayItem) => void
  /** Take a lead nobody owns. */
  onClaim?: (item: DayItem) => void
  /** Put a follow-up off with a reason and a date of one's own. */
  onSnoozeWhy?: (item: DayItem) => void
  busy: boolean
}) {
  const { t, i18n } = useTranslation()
  const { Icon } = KIND_STYLE[item.kind]
  const [dx, setDx] = useState(0)
  const start = useRef<number | null>(null)
  const unassigned = item.kind === 'unassigned'
  const canDone = item.kind !== 'appointment' && !unassigned
  const canSnooze = item.follow_up_id !== null && (item.kind === 'overdue' || item.kind === 'today')

  // The countdown keeps ticking from the deadline, not from the moment the list was fetched.
  const slaTip = item.sla?.kind === 'first_contact' && item.sla.target_minutes && item.sla.basis
    ? t('myDay.slaTip', { target: item.sla.target_minutes, time: new Date(item.sla.deadline).toLocaleTimeString(i18n.language, { hour: 'numeric', minute: '2-digit' }), basis: t(`myDay.slaBasis.${item.sla.basis}`) })
    : item.sla ? t(`myDay.sla.${item.sla.kind}`) : undefined
  const left = item.sla ? Math.round((new Date(item.sla.deadline).getTime() - now) / 60_000) : null
  // The server's reading at fetch time only ever gets worse as the minutes pass, so it is a floor for what is shown.
  const state = item.sla?.state === 'done' ? 'done' : left === null ? null : left < 0 ? 'breached' : item.sla?.state !== 'ok' || left <= 5 ? 'due_soon' : 'ok'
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

  const onDown = (e: React.PointerEvent) => {
    if (!canDone || busy) return
    start.current = e.clientX
  }
  const onMove = (e: React.PointerEvent) => {
    if (start.current === null) return
    const delta = e.clientX - start.current

    if (Math.abs(delta) > 8) setDx(delta)
  }
  const onUp = () => {
    if (start.current !== null && Math.abs(dx) >= SWIPE) onDone(item)

    start.current = null
    setDx(0)
  }

  const tone: Tone = KIND_TONE[item.kind]
  const slaPill = state && item.sla && state !== 'done' && left !== null ? (
    <span
      data-testid={`sla-${item.id}`}
      data-state={state}
      title={slaTip}
      className={cn(
        'rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold tabular-nums',
        state === 'breached' && 'bg-[var(--color-danger)]/12 text-[var(--color-danger)]',
        state === 'due_soon' && 'bg-[var(--color-warning)]/15 text-[var(--color-warning)]',
        state === 'ok' && 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
      )}
    >
      {left < 0 ? `−${span(left, t)}` : span(left, t)}
    </span>
  ) : undefined

  return (
    <div className="relative h-full" data-testid={`day-card-${item.id}`} data-kind={item.kind}>
      {canDone && (
        <div aria-hidden className="absolute inset-0 flex items-center justify-between rounded-2xl bg-[var(--color-success)]/15 px-5 text-[var(--color-success)]">
          <Check className="size-5" /><Check className="size-5" />
        </div>
      )}
      <div
        onPointerDown={onDown}
        onPointerMove={onMove}
        onPointerUp={onUp}
        onPointerCancel={onUp}
        style={{ transform: dx ? `translateX(${dx}px)` : undefined, touchAction: 'pan-y' }}
        className={cn('relative h-full transition-transform', dx === 0 && 'duration-200')}
      >
        {/* The card logic of the automation board: what happened, an arrow, what is asked of you, the action at the foot. */}
        <BoardCard
          title={item.name}
          figure={slaPill}
          tone={tone}
          icon={Icon}
          what={<span title={reason}>{[reason, item.project?.name, item.city].filter(Boolean).join(' · ')}</span>}
          decision={<Link to={`/leads/${item.id}`} className="inline-flex min-h-7 items-center font-semibold hover:underline">{t(`myDay.decision.${item.kind}`)}</Link>}
          decisionIcon={item.priority ? Flag : undefined}
          testId={`day-board-${item.id}`}
          foot={
            <>
              {unassigned && item.can_claim && (
                <button type="button" onClick={() => onClaim?.(item)} disabled={busy} data-testid={`claim-${item.id}`}
                  className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3.5 text-[0.875rem] font-semibold text-[var(--brand-ink)]">
                  <HandHeart className="size-4" aria-hidden />{t('myDay.claim')}
                </button>
              )}
              {!unassigned && <a href={telLink(item.phone) ?? undefined} onClick={() => onCall(item, 'call')} aria-label={t('myDay.call')} data-testid={`call-${item.id}`}
                className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3.5 text-[0.875rem] font-semibold text-[var(--brand-ink)]">
                <Phone className="size-4" aria-hidden />{t('myDay.call')}
              </a>}
              {!unassigned && <a href={whatsappLink(item.whatsapp, item.message?.full) ?? undefined} title={item.message ? t('myDay.withMessage') : undefined} target="_blank" rel="noreferrer" onClick={() => onCall(item, 'whatsapp')} aria-label={t('myDay.whatsapp')} data-testid={`wa-${item.id}`}
                className="pressable inline-flex size-9 items-center justify-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink)]">
                <MessageCircle className="size-4" aria-hidden />
              </a>}
              {!unassigned && <button type="button" onClick={() => onOutcome(item)} data-testid={`outcome-${item.id}`}
                className="pressable inline-flex h-9 items-center rounded-full bg-[var(--color-chrome-fill)] px-3 text-[0.875rem] font-medium">{t('myDay.result')}</button>}
              {!unassigned && onVisit && (
                <button type="button" onClick={() => onVisit(item)} aria-label={t('myDay.visit')} title={t('myDay.visit')} data-testid={`visit-${item.id}`}
                  className="pressable inline-flex size-9 items-center justify-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink)]">
                  <CalendarPlus className="size-4" aria-hidden />
                </button>
              )}
              {canSnooze && (
                <span className="inline-flex flex-wrap items-center gap-1" role="group" aria-label={t('myDay.snooze.label')}>
                  {(['hour', 'tonight', 'tomorrow'] as const).map((key) => (
                    <button key={key} type="button" onClick={() => onSnooze(item, snooze[key])} data-testid={`snooze-${key}-${item.id}`}
                      className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
                      {t(`myDay.snooze.${key}`)}
                    </button>
                  ))}
                  <button type="button" onClick={() => onSnoozeWhy?.(item)} data-testid={`snooze-why-${item.id}`}
                    className="pressable rounded-full border border-[var(--color-border)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
                    {t('myDay.snooze.custom')}
                  </button>
                </span>
              )}
              {canDone && (
                <button type="button" onClick={() => onDone(item)} disabled={busy} aria-label={t('myDay.done')} title={t('myDay.done')} data-testid={`done-${item.id}`}
                  className="pressable ms-auto inline-flex size-9 items-center justify-center rounded-full bg-[var(--color-success)]/15 text-[var(--color-success)]">
                  <Check className="size-4" aria-hidden />
                </button>
              )}
            </>
          }
        />
      </div>
    </div>
  )
}
