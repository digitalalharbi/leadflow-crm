import { useState } from 'react'
import { CalendarClock, CheckCheck, MessageCircle, PenLine, Phone, UserX } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import type { LeadListItem } from '@/types/api'
import { InterestBadge, RingProgress } from '@/components/visual'
import { NextActionChip } from '@/components/leads/NextActionChip'
import { LeadAvatar } from '@/components/leads/LeadAvatar'
import { RowAction, Track } from '@/components/leads/LeadRow'
import { LeadQuickSheet, type QuickMode } from '@/components/leads/LeadQuickSheet'
import { QuickStageSheet } from '@/components/leads/QuickStageSheet'
import { OutcomeSheet } from '@/components/mobile/OutcomeSheet'
import { SmartTable, type SmartColumn } from '@/components/ui/SmartTable'
import { useSalesFlow } from '@/features/salesFlow'
import { cn } from '@/lib/cn'
import { formatDue } from '@/lib/format'

/** The row's own tools. The press never reaches the row, so using one never opens the lead. */
function Actions({ lead }: { lead: LeadListItem }) {
  const { t } = useTranslation()
  const [quick, setQuick] = useState<QuickMode | null>(null)
  const [stageOpen, setStageOpen] = useState(false)
  const flow = useSalesFlow({ lead: { id: lead.id, phone: lead.phone, whatsapp: lead.whatsapp }, onRecorded: () => undefined })

  return (
    <span className="flex items-center justify-end gap-0.5" data-testid="lead-row-actions" onClick={(event) => event.stopPropagation()}>
      <RowAction label={t('leads.call')} tone="call" href={flow.call.href ?? '#'} disabled={flow.call.disabled} onClick={flow.call.onClick}><Phone className="size-4" aria-hidden /></RowAction>
      {flow.whatsapp.internal || !flow.whatsapp.href ? (
        <Link to={`/leads/${lead.id}`} aria-label={t('leads.whatsapp')} title={t('leads.whatsapp')} className="pressable grid size-9 shrink-0 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--color-chrome-fill)] hover:text-[var(--color-status-won)]"><MessageCircle className="size-4" aria-hidden /></Link>
      ) : (
        <RowAction label={t('leads.whatsapp')} tone="wa" href={flow.whatsapp.href} target="_blank" rel="noreferrer" onClick={flow.whatsapp.onOpened} disabled={flow.whatsapp.disabled}><MessageCircle className="size-4" aria-hidden /></RowAction>
      )}
      <span className="flex max-md:hidden">
        <RowAction label={t('leadsHub.note')} onClick={() => setQuick('note')}><PenLine className="size-4" aria-hidden /></RowAction>
        <RowAction label={t('leadsHub.followUp')} onClick={() => setQuick('followup')}><CalendarClock className="size-4" aria-hidden /></RowAction>
        <RowAction label={t('leadsHub.outcome')} onClick={() => flow.outcome.setOpen(true)}><CheckCheck className="size-4" aria-hidden /></RowAction>
      </span>
      <button type="button" className="sr-only" onClick={() => setStageOpen(true)} data-testid="lead-row-stage-open">{t('leadsHub.stage.open')}</button>
      <QuickStageSheet leadId={lead.id} name={lead.full_name} current={lead.status} open={stageOpen} onClose={() => setStageOpen(false)} />
      <LeadQuickSheet leadId={lead.id} name={lead.full_name} mode={quick} onClose={() => setQuick(null)} />
      <OutcomeSheet open={flow.outcome.open} onClose={() => flow.outcome.setOpen(false)} onSave={flow.outcome.save} pending={flow.outcome.pending} online={flow.outcome.online} hasNext={false} />
    </span>
  )
}

/**
 * The customers list as one dense table, 40px a row: who, stage, warmth, owner, next step, and the tools. Ordering,
 * paging and filters stay on the server (no `sort` is passed to the table), so the rows are exactly what the card above
 * counted. A phone drops the secondary columns instead of scrolling sideways; the name cell keeps the phone and stage.
 */
export function LeadsTable({ leads, selected, onToggle, onOpen, dimmed }: {
  leads: LeadListItem[]
  selected: string[]
  onToggle: (id: string) => void
  onOpen: (id: string) => void
  dimmed?: boolean
}) {
  const { t, i18n } = useTranslation()
  const [stageFor, setStageFor] = useState<LeadListItem | null>(null)

  const columns: SmartColumn<LeadListItem>[] = [
    {
      key: 'pick', label: '', className: 'w-9',
      render: (lead) => (
        <input type="checkbox" checked={selected.includes(lead.id)} onChange={() => onToggle(lead.id)} onClick={(event) => event.stopPropagation()} aria-label={t('leads.bulk.selectRow', { name: lead.full_name })} data-testid="lead-select" className="size-4 accent-[var(--brand)]" />
      ),
    },
    {
      key: 'name', label: t('leads.name'), className: 'w-[46%] md:w-[24%]',
      render: (lead) => (
        <span className="flex min-w-0 items-center gap-2">
          <LeadAvatar name={lead.full_name} temperature={lead.temperature} priority={lead.is_priority} />
          <span className="min-w-0">
            <Link to={`/leads/${lead.id}`} title={lead.full_name} onClick={(event) => { event.preventDefault(); event.stopPropagation(); onOpen(lead.id) }} className="block truncate font-semibold hover:text-[var(--brand)]">{lead.full_name}</Link>
            <span className="flex min-w-0 items-center gap-1.5 text-[0.75rem] leading-tight text-[var(--color-ink-muted)]">
              <span className="shrink-0 font-semibold md:hidden">{t(`status.${lead.status}`)}</span>
              {lead.phone && <span className="tabular min-w-0 truncate md:shrink-0" dir="ltr" title={lead.phone}>{lead.phone}</span>}
            </span>
          </span>
        </span>
      ),
    },
    {
      key: 'stage', label: t('leads.status'), hideBelow: 'md', className: 'w-[15%]',
      render: (lead) => <span onClick={(event) => event.stopPropagation()}><Track status={lead.status} onOpen={() => setStageFor(lead)} /></span>,
    },
    {
      key: 'source', label: t('leads.source'), hideBelow: 'md', className: 'w-[13%]',
      render: (lead) => {
        const platform = lead.platform ? t(`platforms.${lead.platform}`, { defaultValue: lead.platform }) : null
        const line = [platform, lead.campaign_name].filter(Boolean).join(' · ')

        return <span title={line || undefined} data-testid="lead-row-source">{line || <span className="text-[var(--color-ink-subtle)]">—</span>}</span>
      },
    },
    {
      key: 'score', label: t('leads.score'), hideBelow: 'sm', align: 'end', className: 'w-28',
      render: (lead) => (
        <span className="flex items-center justify-end gap-1.5">
          {lead.interest_level && lead.interest_level !== 'cold' && <InterestBadge level={lead.interest_level} testId="lead-interest" />}
          {lead.health && (
            <span title={t('intel.health')} data-testid="lead-health" data-level={lead.health.level}>
              <RingProgress value={lead.health.value} size={22} thickness={4} tone={lead.health.level === 'high' ? 'good' : lead.health.level === 'medium' ? 'warn' : 'bad'} label={t('intel.health')} />
            </span>
          )}
          <span data-testid="lead-score" title={t('leads.score')} className="font-bold">{lead.score ?? '—'}</span>
        </span>
      ),
    },
    {
      key: 'owner', label: t('leadsHub.owner'), hideBelow: 'md', className: 'w-[13%]',
      render: (lead) => lead.assignee
        ? <span title={lead.assignee.name}>{lead.assignee.name}</span>
        : <span className="inline-flex items-center gap-1 font-medium text-[var(--color-warning)]"><UserX className="size-3.5" aria-hidden />{t('leadsHub.noOwner')}</span>,
    },
    {
      key: 'next', label: t('leads.nextFollowUp'), hideBelow: 'md', className: 'w-[17%]',
      // What to do with the customer now, then when: the same chip and reason the work queue shows.
      render: (lead) => (
        <span data-testid="lead-row-next" className="flex min-w-0 items-center gap-1.5">
          <NextActionChip action={lead.next_action} />
          {lead.next_follow_up_at
            ? <span className={cn('truncate whitespace-nowrap text-[0.8125rem]', lead.is_overdue ? 'font-medium text-[var(--color-status-lost)]' : 'text-[var(--color-ink-muted)]')}>{formatDue(lead.next_follow_up_at, i18n.language, lead.is_overdue)}</span>
            : !lead.next_action && <span className="text-[var(--color-ink-subtle)]">—</span>}
        </span>
      ),
    },
    { key: 'tools', label: '', align: 'end', className: 'w-[7.5rem] md:w-[11.5rem]', render: (lead) => <Actions lead={lead} /> },
  ]

  return (
    <div data-testid="leads-table-scroller" className={cn(dimmed && 'opacity-60 transition-opacity')}>
      <SmartTable rows={leads} columns={columns} rowKey={(lead) => lead.id} onOpen={(lead) => onOpen(lead.id)} maxHeight="calc(100dvh - 22rem)" testId="leads-table"
        rowAttrs={(lead) => ({ 'data-testid': 'lead-row', 'data-temperature': lead.temperature })} />
      {stageFor && <QuickStageSheet leadId={stageFor.id} name={stageFor.full_name} current={stageFor.status} open onClose={() => setStageFor(null)} />}
    </div>
  )
}
