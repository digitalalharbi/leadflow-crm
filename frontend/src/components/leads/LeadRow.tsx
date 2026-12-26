import { useState } from 'react'
import { Link } from 'react-router-dom'
import { CalendarClock, CheckCheck, MessageCircle, PenLine, Phone, UserX } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { LeadListItem, LeadStatus } from '@/types/api'
import { platformColor } from '@/components/charts'
import { CLASSIFICATION_COLOR } from '@/components/visual/classification'
import { InterestBadge, RingProgress } from '@/components/visual'
import { LeadAvatar } from '@/components/leads/LeadAvatar'
import { NextActionChip } from '@/components/leads/NextActionChip'
import { QualificationMark } from '@/components/leads/QualificationMark'
import { SlaRing } from '@/components/leads/SlaRing'
import { QuickStageSheet } from '@/components/leads/QuickStageSheet'
import { LeadQuickSheet, type QuickMode } from '@/components/leads/LeadQuickSheet'
import { OutcomeSheet } from '@/components/mobile/OutcomeSheet'
import { useSalesFlow } from '@/features/salesFlow'
import { cn } from '@/lib/cn'
import { formatDue, formatRelative } from '@/lib/format'

/** The path a lead walks, as seven small steps; the current one is the one that is filled. */
const TRACK: LeadStatus[] = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won']

export function Track({ status, onOpen }: { status: LeadStatus; onOpen: () => void }) {
  const { t } = useTranslation()
  const at = TRACK.indexOf(status)
  const lost = status === 'lost'

  return (
    <button
      type="button"
      onClick={onOpen}
      title={`${t('leadsHub.stage.open')}: ${t(`status.${status}`)}`}
      aria-label={`${t('leadsHub.stage.open')}: ${t(`status.${status}`)}`}
      data-testid="lead-row-stage"
      data-stage={status}
      className="pressable flex min-w-0 flex-col items-start gap-1 rounded-[var(--radius-control)] py-0.5"
    >
      <span className="flex items-center gap-[3px]" aria-hidden>
        {TRACK.map((stage, i) => (
          <span
            key={stage}
            className="h-1.5 w-3.5 rounded-full"
            style={{ background: lost ? 'var(--color-status-lost)' : i <= at ? (stage === 'won' ? 'var(--color-status-won)' : 'var(--brand)') : 'var(--color-chrome-fill)', opacity: lost ? 0.35 : 1 }}
          />
        ))}
      </span>
      <span title={t(`status.${status}`)} className="max-w-full truncate text-[0.8125rem] font-medium" style={{ color: lost ? 'var(--color-status-lost)' : undefined }}>{t(`status.${status}`)}</span>
    </button>
  )
}

export function RowAction({ label, children, tone, ...rest }: { label: string; tone?: 'call' | 'wa'; children: React.ReactNode } & (
  | { href: string; target?: string; rel?: string; onClick?: () => void; disabled?: boolean }
  | { href?: undefined; onClick: () => void; disabled?: boolean }
)) {
  const cls = cn(
    'pressable grid size-9 shrink-0 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--color-chrome-fill)] hover:text-[var(--brand)]',
    tone === 'call' && 'bg-[var(--brand-soft)] text-[var(--brand)]',
    tone === 'wa' && 'hover:text-[var(--color-status-won)]',
    rest.disabled && 'pointer-events-none opacity-40',
  )

  return rest.href !== undefined
    ? <a href={rest.href} target={rest.target} rel={rest.rel} onClick={rest.onClick} aria-label={label} title={label} className={cls}>{children}</a>
    : <button type="button" onClick={rest.onClick} disabled={rest.disabled} aria-label={label} title={label} className={cls}>{children}</button>
}

/**
 * A lead as ONE dense row, on every screen width: who, where from, how far along (the track), how warm, what to do
 * next and when, and the actions that finish it — call, WhatsApp, note/reminder, and "how did it go". The stage is
 * the control that moves it. Nothing is a menu; on a phone the same row wraps to two lines instead of becoming a
 * different component.
 */
export function LeadRow({ lead, selected, onToggle }: { lead: LeadListItem; selected: boolean; onToggle: () => void }) {
  const { t, i18n } = useTranslation()
  const [quick, setQuick] = useState<QuickMode | null>(null)
  const [stageOpen, setStageOpen] = useState(false)
  const flow = useSalesFlow({ lead: { id: lead.id, phone: lead.phone, whatsapp: lead.whatsapp }, onRecorded: () => undefined })
  const platformName = lead.platform ? t(`platforms.${lead.platform}`, { defaultValue: lead.platform }) : null
  const sourceLine = [platformName, lead.campaign_name].filter(Boolean).join(' · ')

  return (
    <li
      data-testid="lead-row"
      data-temperature={lead.temperature}
      className={cn(
        'grid min-w-0 items-center gap-x-3 gap-y-2 border-b border-[var(--color-line)] px-3 py-2.5 last:border-b-0',
        'grid-cols-[auto_minmax(0,1fr)] md:grid-cols-[auto_minmax(0,1.5fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.3fr)_auto] xl:grid-cols-[auto_minmax(0,1.5fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.3fr)_minmax(0,1fr)_auto]',
        selected ? 'bg-[var(--brand-soft)]' : 'hover:bg-[var(--color-surface-muted)]',
      )}
    >
      <input
        type="checkbox"
        checked={selected}
        onChange={onToggle}
        aria-label={t('leads.bulk.selectRow', { name: lead.full_name })}
        data-testid="lead-select"
        className="size-4 shrink-0 accent-[var(--brand)]"
      />

      <div className="flex min-w-0 items-center gap-2.5">
        <LeadAvatar name={lead.full_name} temperature={lead.temperature} priority={lead.is_priority} />
        <div className="min-w-0">
          <Link to={`/leads/${lead.id}`} title={lead.full_name} className="flex items-center gap-1.5 font-semibold hover:text-[var(--brand)]">
            {lead.classification && <span className="size-2 shrink-0 rounded-full" style={{ background: CLASSIFICATION_COLOR[lead.classification.key] }} title={t(`classification.${lead.classification.key}`)} />}
            <span className="truncate">{lead.full_name}</span>
          </Link>
          <span className="flex min-w-0 items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]">
            {lead.phone && <span className="tabular shrink-0" dir="ltr">{lead.phone}</span>}
            {lead.project?.name && <span className="truncate" title={lead.project.name}>· {lead.project.name}</span>}
          </span>
        </div>
      </div>

      {/* The tools: always at the end of the row, so the thumb finds them in the same place on every lead. */}
      <div className="order-last col-span-full flex items-center justify-between gap-0.5 md:col-span-1 md:justify-end" data-testid="lead-row-actions">
        <RowAction label={t('leads.call')} tone="call" href={flow.call.href ?? '#'} disabled={flow.call.disabled} onClick={flow.call.onClick}><Phone className="size-4" aria-hidden /></RowAction>
        {flow.whatsapp.internal || !flow.whatsapp.href ? (
          <Link to={`/leads/${lead.id}`} aria-label={t('leads.whatsapp')} title={t('leads.whatsapp')} className="pressable grid size-9 shrink-0 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--color-chrome-fill)] hover:text-[var(--color-status-won)]"><MessageCircle className="size-4" aria-hidden /></Link>
        ) : (
          <RowAction label={t('leads.whatsapp')} tone="wa" href={flow.whatsapp.href} target="_blank" rel="noreferrer" onClick={flow.whatsapp.onOpened} disabled={flow.whatsapp.disabled}><MessageCircle className="size-4" aria-hidden /></RowAction>
        )}
        <RowAction label={t('leadsHub.note')} onClick={() => setQuick('note')}><PenLine className="size-4" aria-hidden /></RowAction>
        <RowAction label={t('leadsHub.followUp')} onClick={() => setQuick('followup')}><CalendarClock className="size-4" aria-hidden /></RowAction>
        <RowAction label={t('leadsHub.outcome')} onClick={() => flow.outcome.setOpen(true)}><CheckCheck className="size-4" aria-hidden /></RowAction>
      </div>

      {/* Where from, and how far along: on a phone these two sit under the name, full width. */}
      <div className="col-span-full flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-2 md:contents">
        <div className="flex min-w-0 items-center gap-1.5" data-testid="lead-row-source">
          {lead.platform && <span className="size-2.5 shrink-0 rounded-full" style={{ background: platformColor(lead.platform) }} aria-hidden />}
          <span className="min-w-0 truncate text-[0.875rem]" title={sourceLine || undefined}>{sourceLine || <span className="text-[var(--color-ink-subtle)]">—</span>}</span>
        </div>

        <div className="flex min-w-0 items-center gap-2">
          <Track status={lead.status} onOpen={() => setStageOpen(true)} />
          <QualificationMark status={lead.qualification_status} />
        </div>

        <div className="flex w-full min-w-0 flex-wrap items-center gap-x-2 gap-y-1 md:w-auto" data-testid="lead-row-next">
          <span className="flex items-center gap-1.5" data-testid="lead-score" title={t('leads.score')}>
            <span className="text-[1rem] font-bold tabular-nums">{lead.score ?? 0}</span>
            <span className="block h-1.5 w-10 overflow-hidden rounded-full bg-[var(--color-surface-sunken)]" aria-hidden>
              <span className="block h-full rounded-full" style={{ width: `${Math.min(100, lead.score ?? 0)}%`, background: `var(--color-temp-${lead.temperature})` }} />
            </span>
          </span>
          {lead.interest_level && lead.interest_level !== 'cold' && <InterestBadge level={lead.interest_level} testId="lead-interest" />}
          {lead.health && (
            <span title={t('intel.health')} data-testid="lead-health" data-level={lead.health.level}>
              <RingProgress value={lead.health.value} size={24} thickness={4} tone={lead.health.level === 'high' ? 'good' : lead.health.level === 'medium' ? 'warn' : 'bad'} label={t('intel.health')} />
            </span>
          )}
          <SlaRing sla={lead.sla} />
          <NextActionChip action={lead.next_action} />
          {lead.next_follow_up_at && (
            <span className={cn('inline-flex items-center gap-1 whitespace-nowrap text-[0.8125rem]', lead.is_overdue ? 'font-medium text-[var(--color-status-lost)]' : 'text-[var(--color-ink-muted)]')}>
              <CalendarClock className="size-3.5" aria-hidden />
              {formatDue(lead.next_follow_up_at, i18n.language, lead.is_overdue)}
            </span>
          )}
        </div>

        <span className="hidden min-w-0 truncate text-[0.8125rem] text-[var(--color-ink-muted)] xl:block" title={lead.assignee?.name ?? t('leadsHub.noOwner')}>
          {lead.assignee
            ? <>{lead.assignee.name} · {lead.last_contact_at ? formatRelative(lead.last_contact_at, i18n.language) : t('leads.neverContacted')}</>
            : <span className="inline-flex items-center gap-1 font-medium text-[var(--color-warning)]"><UserX className="size-3.5" aria-hidden />{t('leadsHub.noOwner')}</span>}
        </span>
      </div>

      <QuickStageSheet leadId={lead.id} name={lead.full_name} current={lead.status} open={stageOpen} onClose={() => setStageOpen(false)} />
      <LeadQuickSheet leadId={lead.id} name={lead.full_name} mode={quick} onClose={() => setQuick(null)} />
      <OutcomeSheet open={flow.outcome.open} onClose={() => flow.outcome.setOpen(false)} onSave={flow.outcome.save} pending={flow.outcome.pending} online={flow.outcome.online} hasNext={false} />
    </li>
  )
}
