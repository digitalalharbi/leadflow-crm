import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, ArrowRight, CalendarClock, FolderKanban, Megaphone, Phone, UserRound } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { SlaClock } from '@/components/inbox/SlaClock'
import { Button } from '@/components/ui'
import { StatusBadge } from '@/components/ui/Badge'
import type { InboxItem } from '@/features/inbox'
import { assignLead, fetchAssignableUsers, fetchLead } from '@/features/leads'
import { formatRelative } from '@/lib/format'
import { can, useAuth } from '@/stores/auth'

/**
 * Who the conversation is with, at a glance and beside it: stage, project, source, the next follow-up, the answer clock,
 * the owner (handed on with one tap) and qualification. Everything here is the lead's own data; an absent value is a
 * dash. It is a panel next to the thread on a desktop and the third step of the phone flow.
 */
export function ContextPanel({ item, onBack }: { item: InboxItem; onBack: () => void }) {
  const { t, i18n } = useTranslation()
  const Back = i18n.dir() === 'rtl' ? ArrowRight : ArrowLeft
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const lead = useQuery({ queryKey: ['lead', item.lead.id], queryFn: () => fetchLead(item.lead.id) })
  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, staleTime: 5 * 60_000, enabled: can.assignLeads(user) })
  const [owner, setOwner] = useState(item.owner_id ?? '')
  const reassign = useMutation({
    mutationFn: (to: string) => assignLead(item.lead.id, to || null),
    onSuccess: (_, to) => { setOwner(to); for (const key of ['inbox', 'inbox-counts', 'communications-centre']) void queryClient.invalidateQueries({ queryKey: [key] }) },
  })
  const l = lead.data?.lead

  const row = (Icon: LucideIcon, label: string, value: string | null | undefined, testId: string) => (
    <li className="flex min-w-0 items-center gap-2 text-[0.875rem]" data-testid={testId}>
      <Icon className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-label={label} />
      <span className="min-w-0 flex-1 truncate" title={value ?? undefined} dir="auto">{value || '—'}</span>
    </li>
  )

  return (
    <aside className="flex h-full min-w-0 flex-col gap-3 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid="inbox-context">
      <header className="flex min-w-0 items-center gap-2">
        <button type="button" onClick={onBack} className="pressable grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] lg:hidden" aria-label={t('common.back')} data-testid="inbox-context-back"><Back className="size-4" aria-hidden /></button>
        <h3 className="min-w-0 flex-1 truncate font-extrabold" title={item.lead.full_name ?? undefined}>{item.lead.full_name ?? '—'}</h3>
        <SlaClock sla={item.sla} />
      </header>

      <div className="flex flex-wrap items-center gap-1.5">
        {(l?.status ?? item.stage) && <StatusBadge status={(l?.status ?? item.stage)!} />}
        {l?.is_priority && <span className="rounded-full bg-[var(--status-warn-bg)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--status-warn-ink)]">{t('inbox.priority')}</span>}
      </div>

      <ul className="space-y-1.5">
        {row(Phone, t('inbox.ctx.phone'), l?.whatsapp ?? l?.phone, 'ctx-phone')}
        {row(FolderKanban, t('inbox.ctx.project'), l?.project?.name, 'ctx-project')}
        {row(Megaphone, t('inbox.ctx.source'), [l?.platform, l?.campaign_name].filter(Boolean).join(' · '), 'ctx-source')}
        {row(CalendarClock, t('inbox.ctx.next'), l?.next_follow_up_at ? formatRelative(l.next_follow_up_at, i18n.language) : null, 'ctx-next')}
        {row(UserRound, t('inbox.ctx.owner'), item.owner, 'ctx-owner')}
      </ul>

      {can.assignLeads(user) && (
        <OptionChips
          label={t('inbox.reassign')}
          testId="inbox-owner"
          value={owner}
          onChange={(to) => reassign.mutate(to)}
          options={[{ key: '', label: t('inbox.who_unassigned') }, ...(users.data ?? []).map((u) => ({ key: u.id, label: u.name }))]}
        />
      )}

      <QualifyChips ids={[item.lead.id]} status={l?.qualification_status} testId="inbox-qualify" />

      <Link to={`/leads/${item.lead.id}`} className="mt-auto"><Button variant="outline" className="w-full">{t('inbox.openLead')}</Button></Link>
    </aside>
  )
}
