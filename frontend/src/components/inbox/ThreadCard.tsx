import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, Archive, ArrowUpRight, Check, Mail, MessageCircle, MessageSquareText, Reply, ShieldCheck, UserRound } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { SlaClock } from '@/components/inbox/SlaClock'
import { StatusBadge } from '@/components/ui/Badge'
import { assignLead, fetchAssignableUsers } from '@/features/leads'
import type { InboxItem } from '@/features/inbox'
import { formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'

type Panel = 'qualify' | 'assign' | null

const MARK = {
  whatsapp: { Icon: MessageCircle, tone: 'bg-[color-mix(in_srgb,var(--color-status-won)_16%,transparent)] text-[var(--color-status-won)]' },
  email: { Icon: Mail, tone: 'bg-[color-mix(in_srgb,var(--color-status-new)_16%,transparent)] text-[var(--color-status-new)]' },
} as const

/**
 * One conversation as a card: who, on which channel, what state it is in, how long they have waited against the
 * target, the last thing said — and the four things a person does next, one tap each. Replying and choosing a
 * template open the thread; qualifying and handing on happen right on the card.
 */
export function ThreadCard({ item, picked, canAssign, onPick, onOpen, i18nLang }: {
  item: InboxItem
  picked: boolean
  canAssign: boolean
  onPick: () => void
  onOpen: (templates: boolean) => void
  i18nLang: string
}) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [panel, setPanel] = useState<Panel>(null)
  const [owner, setOwner] = useState(item.owner_id ?? '')
  const channel = item.channel ?? 'whatsapp'
  const { Icon, tone } = MARK[channel]

  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, staleTime: 5 * 60_000, enabled: canAssign && panel === 'assign' })
  const reassign = useMutation({
    mutationFn: (to: string) => assignLead(item.lead.id, to || null),
    onSuccess: (_, to) => {
      setOwner(to)
      for (const key of ['inbox', 'inbox-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
    },
  })

  const state = item.closed ? 'closed' : item.snoozed_until ? 'snoozed' : item.awaiting_reply ? 'awaiting' : 'answered'
  const stateTone = {
    awaiting: 'bg-[var(--status-warn-bg)] text-[var(--status-warn-ink)]',
    answered: 'bg-[var(--brand-soft)] text-[var(--brand-text)]',
    snoozed: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
    closed: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
  }[state]
  const StateIcon = { awaiting: ArrowUpRight, answered: Check, snoozed: AlarmClock, closed: Archive }[state]

  const action = 'pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-3 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'

  return (
    <article
      className={cn('flex min-w-0 flex-col gap-2.5 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3 transition-shadow hover:shadow-sm', picked && 'ring-2 ring-[var(--brand)]', item.sla?.state === 'breached' && !picked && 'border-[color-mix(in_srgb,var(--color-status-lost)_45%,var(--color-line))]')}
      data-testid="inbox-card"
      data-state={state}
    >
      <div className="flex items-center gap-2.5">
        <button type="button" role="checkbox" aria-checked={picked} aria-label={t('inbox.bulk.select', { name: item.lead.full_name ?? '' })} onClick={onPick} data-testid="inbox-select" className="grid size-9 shrink-0 place-items-center">
          <span className={cn('grid size-5 place-items-center rounded-full border', picked ? 'border-[var(--brand)] bg-[var(--brand)] text-[var(--brand-ink)]' : 'border-[var(--color-line)]')}>
            {picked && <Check className="size-3.5" aria-hidden />}
          </span>
        </button>
        <button type="button" onClick={() => onOpen(false)} className="flex min-w-0 flex-1 items-center gap-2.5 text-start" data-testid="inbox-item">
          <span className={cn('grid size-9 shrink-0 place-items-center rounded-full', tone)} title={t(`inbox.channel_${channel}`)}>
            <Icon className="size-4" aria-hidden />
          </span>
          <span className="min-w-0 flex-1">
            <span className="flex items-center gap-1.5">
              <span className={cn('truncate', item.unread ? 'font-bold' : 'font-semibold')} title={item.lead.full_name ?? undefined}>{item.lead.full_name ?? '—'}</span>
              {item.unread && <span className="size-2 shrink-0 rounded-full bg-[var(--color-brand)]" aria-label={t('inbox.unread')} data-testid="inbox-unread-dot" />}
            </span>
            <span className="tabular block text-[0.75rem] text-[var(--color-ink-3)]">{formatRelative(item.at, i18nLang)}</span>
          </span>
        </button>
        <SlaClock sla={item.sla} />
      </div>

      <div className="flex flex-wrap items-center gap-1.5">
        <span className={cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.75rem] font-semibold', stateTone)} data-testid="inbox-state">
          <StateIcon className="size-3.5" aria-hidden />
          {t(`inbox.state_${state}`)}
        </span>
        {item.stage && <StatusBadge status={item.stage} className="!py-0 !text-[0.75rem]" />}
        {item.qualification === 'qualified' && <span className="inline-flex items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-status-won)_14%,transparent)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--color-status-won)]" title={t('qualify.yes')}><ShieldCheck className="size-3.5" aria-hidden />{t('qualify.yes')}</span>}
      </div>

      <p className="line-clamp-2 min-w-0 break-words text-[0.875rem] text-[var(--color-ink-2)]">
        {item.direction === 'outbound' && <span className="font-semibold text-[var(--color-ink-3)]">{t(item.automated ? 'whatsapp.automated' : 'inbox.you')}: </span>}
        {item.preview ?? '—'}
      </p>

      <div className="mt-auto flex flex-wrap items-center gap-1.5">
        <button type="button" onClick={() => onOpen(false)} className={cn(action, 'bg-[var(--brand)] text-[var(--brand-ink)] hover:text-[var(--brand-ink)]')} data-testid="inbox-reply">
          <Reply className="size-4" aria-hidden />{t('inbox.act.reply')}
        </button>
        <button type="button" onClick={() => onOpen(true)} className={action} title={t('inbox.act.template')} aria-label={t('inbox.act.template')} data-testid="inbox-template">
          <MessageSquareText className="size-4" aria-hidden />
        </button>
        <button type="button" onClick={() => setPanel(panel === 'qualify' ? null : 'qualify')} aria-pressed={panel === 'qualify'} className={cn(action, panel === 'qualify' && 'bg-[var(--brand-soft)] text-[var(--brand-text)]')} title={t('qualify.title')} aria-label={t('qualify.title')} data-testid="inbox-act-qualify">
          <ShieldCheck className="size-4" aria-hidden />
        </button>
        {canAssign && (
          <button type="button" onClick={() => setPanel(panel === 'assign' ? null : 'assign')} aria-pressed={panel === 'assign'} className={cn(action, panel === 'assign' && 'bg-[var(--brand-soft)] text-[var(--brand-text)]')} title={t('inbox.reassign')} aria-label={t('inbox.reassign')} data-testid="inbox-act-assign">
            <UserRound className="size-4" aria-hidden />
          </button>
        )}
        <span className={cn('ms-auto max-w-28 truncate text-[0.75rem]', item.owner ? 'text-[var(--color-ink-3)]' : 'font-medium text-[var(--color-warning)]')} title={item.owner ?? t('inbox.who_unassigned')}>
          {item.owner ?? t('inbox.who_unassigned')}
        </span>
      </div>

      {panel === 'qualify' && <QualifyChips ids={[item.lead.id]} status={item.qualification ?? undefined} onDone={() => setPanel(null)} testId="inbox-card-qualify" />}
      {panel === 'assign' && (
        <OptionChips
          label={t('inbox.reassign')}
          testId="inbox-card-owner"
          value={owner}
          onChange={(to) => reassign.mutate(to)}
          options={[{ key: '', label: t('inbox.who_unassigned') }, ...(users.data ?? []).map((u) => ({ key: u.id, label: u.name }))]}
        />
      )}
    </article>
  )
}
