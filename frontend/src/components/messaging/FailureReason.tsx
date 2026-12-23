import { Info, KeyRound, Settings2, UserRound } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import type { Actor, Reason, ReasonKind } from '@/features/messaging'

const ACTOR_ICON: Record<Actor, LucideIcon> = { owner: KeyRound, admin: Settings2, rep: UserRound, none: Info }

/** Where the person who must act goes next; the platform owner's own steps have no link here. */
export const FIX_LINK: Partial<Record<Reason, string>> = {
  whatsapp_not_connected: '/integrations',
  template_not_approved: '/emails?tab=library',
  no_project_files: '/projects',
  window_closed: '/emails?tab=library',
}

/**
 * Why something did not reach a customer, as one chip: the reason, then whose move it is.
 * A set-up gap reads amber (nothing is wrong with the customer or the provider); a real delivery failure reads red;
 * a customer's own choice is neutral and is never presented as a failure.
 */
export function FailureReason({ group, kind, actor, count, className, plain }: { group: Reason; kind: ReasonKind; actor: Actor; count?: number; className?: string; plain?: boolean }) {
  const { t } = useTranslation()
  const Icon = ACTOR_ICON[actor]
  const link = FIX_LINK[group]
  const tone = kind === 'setup' ? 'var(--color-warning)' : kind === 'consent' ? 'var(--color-ink-subtle)' : 'var(--color-danger)'
  const tip = `${t(`messaging.fix.${group}`)} — ${t(`messaging.actor.${actor}`)}`
  const body = (
    <>
      <Icon className="size-3.5 shrink-0" aria-hidden />
      <span className="min-w-0 truncate">{t(`messaging.reason.${group}`)}</span>
      {count !== undefined && <span className="tabular-nums">{count}</span>}
    </>
  )
  const classes = cn('inline-flex max-w-full items-center gap-1 rounded-full px-2.5 py-1 text-[0.8125rem] font-semibold', className)
  const style = { color: `color-mix(in srgb, ${tone} 85%, var(--color-ink))`, background: `color-mix(in srgb, ${tone} 13%, transparent)` }

  return link && actor !== 'owner' && !plain ? (
    <Link to={link} title={tip} className={classes} style={style} data-testid={`reason-${group}`}>{body}</Link>
  ) : (
    <span title={tip} className={classes} style={style} data-testid={`reason-${group}`}>{body}</span>
  )
}
