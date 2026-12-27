import { useQuery } from '@tanstack/react-query'
import { CalendarClock, History, Hourglass } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CompactList, CompactRow, DecisionCard } from '@/components/ui'
import { fetchLeadWorkspace, type WorkspaceAction } from '@/features/workspace360'
import { formatDate } from '@/lib/format'
import { formatNumber } from '@/lib/formatNumber'

/**
 * The customer in one card: how long they have been in this stage (and whether that is stuck), why it is late,
 * the last things done, what is coming and the one thing to do next with its reason. Everything comes from the
 * server's `/workspace` read, so it cannot disagree with the lists it summarises.
 */
/** Actions the page can carry out itself (the same ones its next-action banner runs). */
const RUNNABLE = new Set(['call_now', 'follow_up', 'reply_now', 'book_meeting', 'send_whatsapp', 'nurture', 'send_email', 'send_brochure', 'close_lost', 'offer_reservation', 'confirm_reservation', 'close_sale'])

export function LeadWorkspaceCard({ leadId, version, onAct }: { leadId: string; version?: number; onAct?: (action: string) => void }) {
  const { t } = useTranslation()
  const { data } = useQuery({ queryKey: ['lead-workspace', leadId, version], queryFn: () => fetchLeadWorkspace(leadId) })

  if (!data) return null

  const { stage, delay, source, next_action: next } = data
  const closed = stage.status === 'won' || stage.status === 'lost'

  return (
    <Card className="mb-3" data-testid="lead-workspace">
      <div className="flex flex-wrap items-center gap-1.5 px-3 pt-3">
        <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium" data-testid="workspace-dwell" title={t('workspace360.dwellTitle')}>
          <Hourglass className="size-3.5" aria-hidden />
          {closed ? t(`status.${stage.status}`) : t('workspace360.dwell', { count: stage.dwell_days, stage: t(`status.${stage.status}`) })}
        </span>
        {stage.stalled && !closed && <span className="rounded-full bg-[var(--color-status-lost-soft,#fee2e2)] px-2.5 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-status-lost)]" data-testid="workspace-stalled">{t('workspace360.stalled')}</span>}
        {delay && !closed && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium" data-testid="workspace-delay" title={t('workspace360.delayTitle')}>{delay.label}</span>}
        {data.opportunity.is_opportunity && <span className="rounded-full bg-[var(--brand-soft)] px-2.5 py-0.5 text-[0.8125rem] font-semibold text-[var(--brand)]" data-testid="workspace-opportunity">{t('workspace360.opportunity')}</span>}
      </div>

      {(source.family || source.campaign) && (
        <div className="flex min-w-0 flex-wrap items-center gap-1.5 px-3 pt-2 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="workspace-source">
          {source.family && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 font-medium">{source.family}</span>}
          {source.campaign && <span className="max-w-[16rem] truncate" title={source.campaign.name} data-testid="workspace-campaign">‹ {source.campaign.name}</span>}
          {source.ad && <span className="max-w-[14rem] truncate" title={source.ad.name} data-testid="workspace-ad">‹ {source.ad.name}</span>}
          {source.campaign && <b className="tabular-nums" dir="ltr" title={t('workspace360.costPerOpportunity')} data-testid="workspace-cost">{source.campaign.cost_per_opportunity === null ? '—' : formatNumber(source.campaign.cost_per_opportunity)}</b>}
        </div>
      )}

      {!closed && next.action !== 'none' && (
        <div className="px-3 pt-2">
          <DecisionCard
            testId="workspace-next"
            compact
            severity={next.urgency as 'critical' | 'high' | 'medium' | 'low'}
            title={t(`workspace360.action.${next.action}`, { defaultValue: next.action })}
            what={delay?.label ?? (stage.stalled ? t('workspace360.stalled') : undefined)}
            why={next.reason}
            action={onAct && RUNNABLE.has(next.action) ? { label: t(`workspace360.action.${next.action}`, { defaultValue: next.action }), onRun: () => onAct(next.action) } : undefined}
          />
        </div>
      )}

      <div className="grid gap-x-3 gap-y-1 px-1 pb-1 pt-2 md:grid-cols-2">
        <Section icon={CalendarClock} title={t('workspace360.upcoming')} items={data.upcoming_actions.slice(0, 3)} empty={t('workspace360.noUpcoming')} testId="workspace-upcoming" />
        <Section icon={History} title={t('workspace360.past')} items={data.past_actions.slice(0, 3)} empty="—" testId="workspace-past" />
      </div>
    </Card>
  )
}

function Section({ icon: Icon, title, items, empty, testId }: { icon: typeof History; title: string; items: WorkspaceAction[]; empty: string; testId: string }) {
  const { t } = useTranslation()
  const late = t('workspace360.late')
  return (
    <div className="min-w-0" data-testid={testId}>
      <h3 className="flex items-center gap-1.5 px-2 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]"><Icon className="size-3.5" aria-hidden />{title}</h3>
      {items.length === 0 ? (
        <p className="px-2 py-1 text-[0.875rem] text-[var(--color-ink-subtle)]">{empty}</p>
      ) : (
        <CompactList>
          {items.map((a, i) => (
            <CompactRow key={`${a.kind}-${a.at}-${i}`} title={a.title} subtitle={a.detail ?? undefined} tone={a.late ? 'bad' : 'neutral'} mark={a.late ? late : undefined} figure={formatDate(a.at)} />
          ))}
        </CompactList>
      )}
    </div>
  )
}
