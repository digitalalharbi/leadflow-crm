import type { LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { cn } from '@/lib/cn'
import { StatusMark } from './StatusMark'
import type { Tone } from '@/components/visual/tones'

/**
 * One line of a list: a state mark, a name, one short fact, one figure, one action. The row replaces a card where the
 * thing is one of many alike (a platform, a user, a rule); a card stays for a decision. Height and padding come from the
 * density setting, the font does not change. The name is clipped with the full text on hover; nothing wraps the row open.
 */
export function CompactRow({ title, titleTestId, subtitle, tone = 'neutral', mark, icon, figure, aside, action, onOpen, href, selected, testId, className, children }: {
  title: string
  titleTestId?: string
  subtitle?: string | null
  tone?: Tone
  /** The words behind the state mark (tooltip and accessible name). */
  mark?: string
  icon?: LucideIcon
  figure?: ReactNode
  /** Links of the row's own (chips that open a list): beside the open target, because a link may not hold a link. */
  aside?: ReactNode
  /** The one thing to do; kept out of the open target so a click on it never opens the row too. */
  action?: ReactNode
  onOpen?: () => void
  href?: string
  selected?: boolean
  testId?: string
  className?: string
  children?: ReactNode
}) {
  const body = (
    <>
      {mark !== undefined && <StatusMark tone={tone} label={mark} icon={icon} />}
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[0.9375rem] font-semibold" title={title} data-testid={titleTestId}>{title}</span>
        {subtitle && <span className="block truncate text-[0.8125rem] max-sm:line-clamp-2 max-sm:whitespace-normal max-sm:break-words text-[var(--color-ink-muted)]" title={subtitle}>{subtitle}</span>}
      </span>
      {children}
      {figure !== undefined && figure !== null && <b className="shrink-0 text-[0.9375rem] font-bold tabular-nums" dir="ltr">{figure === '' ? '—' : figure}</b>}
    </>
  )
  const target = 'flex min-w-0 flex-1 items-center gap-2 text-start'

  return (
    <li data-testid={testId} data-tone={tone} data-selected={selected ? 'true' : undefined} className={cn('flex min-h-[var(--row-h)] min-w-0 items-center gap-2 border-b border-[var(--color-border)] px-[var(--row-px)] py-1 last:border-b-0', selected && 'bg-[var(--brand-soft)]', className)}>
      {href ? <Link to={href} className={target}>{body}</Link> : onOpen ? <button type="button" onClick={onOpen} className={target}>{body}</button> : <div className={target}>{body}</div>}
      {aside}
      {action && <span className="shrink-0">{action}</span>}
    </li>
  )
}

/** The list a run of CompactRows sits in: one frame, no cards inside it. */
export function CompactList({ children, className, testId, label }: { children: ReactNode; className?: string; testId?: string; label?: string }) {
  return <ul aria-label={label} data-testid={testId} className={cn('min-w-0 overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-border)] bg-[var(--color-surface-raised)]', className)}>{children}</ul>
}
