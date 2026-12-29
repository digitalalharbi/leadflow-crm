import {
  CalendarPlus, ClipboardCheck, Clock, FileText, Mail, MessageCircle, MessageCircleReply, Phone, PhoneCall, Sprout, UserPlus, XCircle,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

/** What the server's `NextBestAction` answers for one customer: the action, how soon, and the sentence that justifies it. */
export interface NextActionData {
  action: string
  urgency: string
  reason: string
}

export const NEXT_ACTION_ICON: Record<string, LucideIcon> = {
  call_now: PhoneCall,
  reply_now: MessageCircleReply,
  follow_up: Phone,
  book_meeting: CalendarPlus,
  send_whatsapp: MessageCircle,
  send_email: Mail,
  send_brochure: FileText,
  nurture: Sprout,
  close_lost: XCircle,
  schedule_follow_up: Clock,
  assign: UserPlus,
  review_fit: ClipboardCheck,
  prepare_visit: CalendarPlus,
  offer_reservation: ClipboardCheck,
  confirm_reservation: ClipboardCheck,
  close_sale: ClipboardCheck,
}

const COLOR: Record<string, string> = {
  critical: 'var(--color-danger)',
  high: 'var(--color-warning)',
  medium: 'var(--brand)',
  low: 'var(--color-ink-muted)',
}

/** "Wait" and "none" are real answers, but a card that says nothing to do on every quiet customer is a card people stop seeing. */
export function hasNextAction(a: NextActionData | null | undefined): a is NextActionData {
  return Boolean(a) && a!.action !== 'wait' && a!.action !== 'none'
}

/**
 * The suggested next step with its reason, one component for every place that shows it: the customer page (banner),
 * lists (chip), and the home, the inbox and work queues (row). The advice is the control: pass `onAct` or `href` and the
 * whole banner/row does it. The reason is always visible in a banner and a row, and the tooltip on a chip, so the
 * suggestion can be checked, not just obeyed. It draws nothing when there is nothing to do.
 */
export function NextAction({ action, variant = 'banner', onAct, href, testId, className }: {
  action: NextActionData | null | undefined
  variant?: 'banner' | 'row' | 'chip'
  onAct?: (action: string) => void
  href?: string
  testId?: string
  className?: string
}) {
  const { t } = useTranslation()
  if (!hasNextAction(action)) return null

  const Icon = NEXT_ACTION_ICON[action.action] ?? Clock
  const color = COLOR[action.urgency] ?? COLOR.low
  const label = t(`work.action.${action.action}`)
  const tint = `color-mix(in srgb, ${color} 14%, transparent)`

  if (variant === 'chip') {
    return (
      <span
        title={action.reason}
        data-testid={testId ?? 'next-action'}
        data-urgency={action.urgency}
        className={cn('inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[0.875rem] font-medium', className)}
        style={{ background: tint, color }}
      >
        <Icon className="size-3" aria-hidden />
        {label}
      </span>
    )
  }

  const row = variant === 'row'
  const body = (
    <>
      <span
        className={cn('grid shrink-0 place-items-center rounded-full', row ? 'size-7' : 'size-11')}
        style={{ background: tint, color }}
        aria-hidden
      >
        <Icon className={row ? 'size-4' : 'size-5'} />
      </span>
      <span className="min-w-0 flex-1">
        <span className={cn('block font-semibold leading-tight', row ? 'text-[0.9375rem]' : 'text-[1rem]')}>{label}</span>
        <span className={cn('block text-[var(--color-ink-muted)]', row ? 'truncate text-[0.8125rem]' : 'mt-0.5 truncate text-[0.875rem]')} title={action.reason}>{action.reason}</span>
      </span>
    </>
  )
  const frame = cn(
    'flex w-full min-w-0 items-center gap-3 text-start transition-shadow',
    row ? 'rounded-[var(--radius-card)] px-2 py-1.5' : 'rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 pe-4 shadow-[var(--shadow-card)] hover:shadow-[var(--shadow-raised)]',
    className,
  )
  const style = row ? undefined : { boxShadow: `inset 0 0 0 1.5px color-mix(in srgb, ${color} 45%, transparent)` }
  const common = { 'data-testid': testId ?? 'next-best-action', 'data-urgency': action.urgency, className: frame, style }

  if (href) return <Link to={href} {...common}>{body}</Link>
  if (onAct) return <button type="button" onClick={() => onAct(action.action)} {...common}>{body}</button>
  return <div {...common}>{body}</div>
}
