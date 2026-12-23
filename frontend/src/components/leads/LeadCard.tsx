import { useState } from 'react'
import { Link } from 'react-router-dom'
import { CalendarClock, CheckCheck, Mail, MessageCircle, PenLine, Phone, UserX } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { LeadListItem } from '@/types/api'
import { StatusBadge, TemperatureBadge } from '@/components/ui'
import { platformColor } from '@/components/charts'
import { CLASSIFICATION_COLOR } from '@/components/visual/classification'
import { LeadAvatar } from '@/components/leads/LeadAvatar'
import { NextActionChip } from '@/components/leads/NextActionChip'
import { QualificationMark } from '@/components/leads/QualificationMark'
import { SlaRing } from '@/components/leads/SlaRing'
import { QuickStageSheet } from '@/components/leads/QuickStageSheet'
import { InterestBadge } from '@/components/visual'
import { LeadQuickSheet, type QuickMode } from '@/components/leads/LeadQuickSheet'
import { OutcomeSheet } from '@/components/mobile/OutcomeSheet'
import { useSalesFlow } from '@/features/salesFlow'
import { cn } from '@/lib/cn'
import { formatDue, formatRelative } from '@/lib/format'

/** One round, even action: a real link or a button, at least 40px, named for a screen reader and by its tooltip. */
function Action({ label, tone, children, ...rest }: { label: string; tone?: 'call' | 'wa' } & (
  | ({ href: string; target?: string; rel?: string; onClick?: () => void; disabled?: boolean })
  | ({ href?: undefined; onClick: () => void; disabled?: boolean })
) & { children: React.ReactNode }) {
  const cls = cn(
    'pressable grid h-10 min-w-10 flex-1 place-items-center rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] text-[var(--color-ink-muted)] hover:text-[var(--brand)]',
    tone === 'call' && 'bg-[var(--brand-soft)] text-[var(--brand)]',
    tone === 'wa' && 'hover:text-[var(--color-status-won)]',
    rest.disabled && 'pointer-events-none opacity-40',
  )

  if (rest.href !== undefined) {
    return <a href={rest.href} target={rest.target} rel={rest.rel} onClick={rest.onClick} aria-label={label} title={label} className={cls}>{children}</a>
  }

  return <button type="button" onClick={rest.onClick} disabled={rest.disabled} aria-label={label} title={label} className={cls}>{children}</button>
}

/**
 * A lead as one card: who, where it came from, how warm, who owns it, what to do next, when it was
 * last touched, and the six things a rep does to it — call, WhatsApp, email, note, reminder, and
 * "how did it go" — each one tap. Calling hands the number to the phone and asks how it went when
 * the rep comes back, so logging the outcome and setting the next reminder is one sheet.
 *
 * Nothing here is a menu: every action is a visible button.
 */
export function LeadCard({ lead, selected, onToggle }: { lead: LeadListItem; selected: boolean; onToggle: () => void }) {
  const { t, i18n } = useTranslation()
  const [quick, setQuick] = useState<QuickMode | null>(null)
  const [stageOpen, setStageOpen] = useState(false)
  const flow = useSalesFlow({ lead: { id: lead.id, phone: lead.phone, whatsapp: lead.whatsapp }, onRecorded: () => undefined })
  const waProps = flow.whatsapp.internal
    ? null
    : { href: flow.whatsapp.href ?? '', target: '_blank', rel: 'noreferrer', onClick: flow.whatsapp.onOpened }

  return (
    <article
      data-testid="lead-card"
      data-temperature={lead.temperature}
      className={cn(
        'flex min-w-0 flex-col gap-3 rounded-2xl border bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]',
        selected ? 'border-[var(--brand)]' : 'border-[var(--color-line)]',
      )}
    >
      <header className="flex items-start gap-3">
        <input
          type="checkbox"
          checked={selected}
          onChange={onToggle}
          aria-label={t('leads.bulk.selectRow', { name: lead.full_name })}
          data-testid="lead-select"
          className="mt-3 size-4 shrink-0 accent-[var(--brand)]"
        />
        <LeadAvatar name={lead.full_name} temperature={lead.temperature} priority={lead.is_priority} />
        <div className="min-w-0 flex-1">
          <Link to={`/leads/${lead.id}`} title={lead.full_name} className="flex items-center gap-1.5 font-semibold hover:text-[var(--brand)]">
            {lead.classification && (
              <span className="size-2 shrink-0 rounded-full" style={{ background: CLASSIFICATION_COLOR[lead.classification.key] }} aria-hidden />
            )}
            <span className="truncate">{lead.full_name}</span>
          </Link>
          <span className="flex min-w-0 items-center gap-1.5 text-[0.875rem] text-[var(--color-ink-muted)]">
            {lead.platform && <span className="size-2 shrink-0 rounded-full" style={{ background: platformColor(lead.platform) }} aria-hidden />}
            <span className="truncate" title={[lead.platform ? t(`platforms.${lead.platform}`, { defaultValue: lead.platform }) : null, lead.campaign_name].filter(Boolean).join(' · ')}>
              {[lead.platform ? t(`platforms.${lead.platform}`, { defaultValue: lead.platform }) : null, lead.campaign_name ?? lead.project?.name].filter(Boolean).join(' · ') || '—'}
            </span>
          </span>
        </div>
        <SlaRing sla={lead.sla} />
        <TemperatureBadge temperature={lead.temperature} priority={lead.is_priority} />
      </header>

      <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-[0.875rem]">
        {/* The stage is the way to change it: one tap opens the chips, and Lost asks for its reason there. */}
        <button type="button" onClick={() => setStageOpen(true)} title={t('leadsHub.stage.open')} aria-label={`${t('leadsHub.stage.open')}: ${t(`status.${lead.status}`)}`} data-testid="lead-card-stage" className="pressable rounded-full">
          <StatusBadge status={lead.status} />
        </button>
        <QualificationMark status={lead.qualification_status} />
        {lead.interest_level && lead.interest_level !== 'cold' && <InterestBadge level={lead.interest_level} testId="lead-interest" />}
        <NextActionChip action={lead.next_action} />
        {lead.next_follow_up_at && (
          <span className={cn('inline-flex items-center gap-1 whitespace-nowrap', lead.is_overdue ? 'font-medium text-[var(--color-status-lost)]' : 'text-[var(--color-ink-muted)]')}>
            <CalendarClock className="size-3.5" aria-hidden />
            {formatDue(lead.next_follow_up_at, i18n.language, lead.is_overdue)}
          </span>
        )}
      </div>

      <div className="flex items-center justify-between gap-2 text-[0.875rem] text-[var(--color-ink-muted)]">
        <span className={cn('inline-flex min-w-0 items-center gap-1', !lead.assignee && 'font-medium text-[var(--color-warning)]')} title={t('leadsHub.owner')}>
          {lead.assignee ? <span className="truncate">{lead.assignee.name}</span> : (<><UserX className="size-3.5 shrink-0" aria-hidden />{t('leadsHub.noOwner')}</>)}
        </span>
        <span className="shrink-0 whitespace-nowrap" title={t('leads.lastContact')}>
          {lead.last_contact_at ? formatRelative(lead.last_contact_at, i18n.language) : t('leads.neverContacted')}
        </span>
      </div>

      <div className="flex gap-1.5" data-testid="lead-card-actions">
        <Action label={t('leads.call')} tone="call" href={flow.call.href ?? '#'} disabled={flow.call.disabled} onClick={flow.call.onClick}>
          <Phone className="size-[1.125rem]" aria-hidden />
        </Action>
        {waProps ? (
          <Action label={t('leads.whatsapp')} tone="wa" {...waProps} disabled={flow.whatsapp.disabled}>
            <MessageCircle className="size-[1.125rem]" aria-hidden />
          </Action>
        ) : (
          <Link to={`/leads/${lead.id}`} aria-label={t('leads.whatsapp')} title={t('leads.whatsapp')} className="pressable grid h-10 min-w-10 flex-1 place-items-center rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] text-[var(--color-ink-muted)] hover:text-[var(--color-status-won)]">
            <MessageCircle className="size-[1.125rem]" aria-hidden />
          </Link>
        )}
        <Action label={t('leadsHub.email')} href={lead.email ? `mailto:${lead.email}` : '#'} disabled={!lead.email}>
          <Mail className="size-[1.125rem]" aria-hidden />
        </Action>
        <Action label={t('leadsHub.note')} onClick={() => setQuick('note')}><PenLine className="size-[1.125rem]" aria-hidden /></Action>
        <Action label={t('leadsHub.followUp')} onClick={() => setQuick('followup')}><CalendarClock className="size-[1.125rem]" aria-hidden /></Action>
        <Action label={t('leadsHub.outcome')} onClick={() => flow.outcome.setOpen(true)}><CheckCheck className="size-[1.125rem]" aria-hidden /></Action>
      </div>

      <QuickStageSheet leadId={lead.id} name={lead.full_name} current={lead.status} open={stageOpen} onClose={() => setStageOpen(false)} />
      <LeadQuickSheet leadId={lead.id} name={lead.full_name} mode={quick} onClose={() => setQuick(null)} />
      <OutcomeSheet open={flow.outcome.open} onClose={() => flow.outcome.setOpen(false)} onSave={flow.outcome.save} pending={flow.outcome.pending} online={flow.outcome.online} hasNext={false} />
    </article>
  )
}
