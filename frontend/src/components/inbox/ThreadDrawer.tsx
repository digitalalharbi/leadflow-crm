import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, Archive, CircleDot, MailOpen, RotateCcw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiPost } from '@/lib/api'
import { assignLead, fetchAssignableUsers, fetchLead } from '@/features/leads'
import { fetchLeadMessages } from '@/features/conversations'
import { retryLeadMessage } from '@/features/sendSafety'
import { useUi } from '@/stores/ui'
import type { InboxChannel, InboxItem } from '@/features/inbox'
import { OptionChips } from '@/components/boards/FilterChips'
import { StatusBadge } from '@/components/ui/Badge'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { ReplyComposer } from '@/components/inbox/ReplyComposer'
import { SlaClock } from '@/components/inbox/SlaClock'
import { ThreadBubbles } from '@/components/inbox/ThreadBubbles'
import { Button, Drawer, ErrorState, SkeletonTable } from '@/components/ui'
import { can, useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'

const SNOOZE = ['hour', 'tomorrow', 'week'] as const

export function snoozeUntil(kind: (typeof SNOOZE)[number]): string {
  const at = new Date()
  if (kind === 'hour') at.setHours(at.getHours() + 1)
  else if (kind === 'tomorrow') { at.setDate(at.getDate() + 1); at.setHours(9, 0, 0, 0) }
  else { at.setDate(at.getDate() + 7); at.setHours(9, 0, 0, 0) }
  return at.toISOString()
}

/**
 * One conversation, whole: the thread of both channels, the single reply composer, and what can be done with the
 * person without leaving it — read, put aside, close, qualify, hand on. Opening it reads it, for the person who opened it.
 */
export function ThreadDrawer({ item, templates = false, onClose }: { item: InboxItem; templates?: boolean; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  const lead = useQuery({ queryKey: ['lead', item.lead.id], queryFn: () => fetchLead(item.lead.id) })
  const thread = useQuery({ queryKey: ['lead-messages', item.lead.id, 1], queryFn: () => fetchLeadMessages(item.lead.id, 1), refetchInterval: 20_000 })
  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, staleTime: 5 * 60_000, enabled: can.assignLeads(user) })
  const [channel, setChannel] = useState<InboxChannel>(item.channel ?? 'whatsapp')
  const [owner, setOwner] = useState(item.owner_id ?? '')
  const [closed, setClosed] = useState(item.closed)
  const [snoozed, setSnoozed] = useState(Boolean(item.snoozed_until))
  const [unread, setUnread] = useState(false)
  const end = useRef<HTMLDivElement>(null)

  const act = useMutation({
    mutationFn: (body: { action: 'read' | 'unread' | 'snooze' | 'close' | 'reopen'; until?: string }) => apiPost(`/inbox/${item.lead.id}/state`, body),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['inbox-counts'] }),
  })
  const toast = useUi((s) => s.toast)
  const retry = useMutation({
    mutationFn: (messageId: string) => retryLeadMessage(item.lead.id, messageId),
    onSuccess: ({ message }) => {
      for (const key of ['lead-messages', 'inbox', 'inbox-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
      if (message.status === 'failed') toast(message.failure_reason ?? t('whatsapp.status.failed'), 'error')
      else toast(t('sendSafety.retried'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const reassign = useMutation({ mutationFn: (to: string) => assignLead(item.lead.id, to || null), onSuccess: (_, to) => setOwner(to) })

  const marked = useRef(false)
  useEffect(() => {
    if (marked.current) return
    marked.current = true
    act.mutate({ action: 'read' })
  }, [act])

  const messages = (thread.data?.data ?? []).toReversed()
  useEffect(() => { end.current?.scrollIntoView?.({ block: 'end' }) }, [messages.length])

  return (
    <Drawer
      open
      size="lg"
      onClose={onClose}
      testId="inbox-thread"
      title={item.lead.full_name ?? t('inbox.title')}
      footer={(
        <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
          <QualifyChips ids={[item.lead.id]} status={lead.data?.lead.qualification_status} testId="inbox-qualify" />
          <Link to={`/leads/${item.lead.id}`}><Button variant="outline">{t('inbox.openLead')}</Button></Link>
        </div>
      )}
    >
      <div className="mb-3 flex flex-wrap items-center gap-2" data-testid="inbox-actions">
        {item.stage && <StatusBadge status={item.stage} />}
        <SlaClock sla={item.sla} />
        {can.assignLeads(user) && (
          <OptionChips
            label={t('inbox.reassign')}
            testId="inbox-owner"
            value={owner}
            onChange={(to) => reassign.mutate(to)}
            options={[{ key: '', label: t('inbox.who_unassigned') }, ...(users.data ?? []).map((u) => ({ key: u.id, label: u.name }))]}
          />
        )}
      </div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Button size="sm" variant="outline" data-testid="inbox-toggle-unread" onClick={() => { act.mutate({ action: unread ? 'read' : 'unread' }); setUnread(!unread) }}>
          {unread ? <MailOpen className="size-4" /> : <CircleDot className="size-4" />}
          {t(unread ? 'inbox.markRead' : 'inbox.markUnread')}
        </Button>
        {closed || snoozed ? (
          <Button size="sm" variant="outline" data-testid="inbox-reopen" onClick={() => { act.mutate({ action: 'reopen' }); setClosed(false); setSnoozed(false) }}>
            <RotateCcw className="size-4" />
            {t('inbox.reopen')}
          </Button>
        ) : (
          <>
            <span className="inline-flex items-center gap-1" title={t('inbox.snooze')}>
              <AlarmClock className="size-4 text-[var(--color-ink-3)]" aria-hidden />
              {SNOOZE.map((kind) => (
                <button key={kind} type="button" data-testid={`inbox-snooze-${kind}`} onClick={() => { act.mutate({ action: 'snooze', until: snoozeUntil(kind) }); setSnoozed(true) }}
                  className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">
                  {t(`inbox.snooze_${kind}`)}
                </button>
              ))}
            </span>
            <Button size="sm" variant="outline" data-testid="inbox-close" onClick={() => { act.mutate({ action: 'close' }); setClosed(true) }}>
              <Archive className="size-4" />
              {t('inbox.close')}
            </Button>
          </>
        )}
      </div>

      {thread.isError ? (
        <ErrorState message={translateError(thread.error)} onRetry={() => void thread.refetch()} />
      ) : thread.isLoading ? (
        <SkeletonTable rows={3} cols={1} />
      ) : messages.length === 0 ? (
        <p className="py-4 text-center text-[0.9375rem] text-[var(--color-ink-subtle)]" data-testid="thread-empty">—</p>
      ) : (
        <ThreadBubbles messages={messages} onRetry={(m) => retry.mutate(m.id)} retrying={retry.isPending ? retry.variables : null} />
      )}
      <div ref={end} />

      <div className="mt-4 border-t border-[var(--color-line)] pt-3">
        {lead.isError ? (
          <ErrorState message={translateError(lead.error)} onRetry={() => void lead.refetch()} />
        ) : lead.data ? (
          <ReplyComposer lead={lead.data.lead} channel={channel} onChannel={setChannel} autoTemplates={templates} />
        ) : (
          <SkeletonTable rows={2} cols={1} />
        )}
      </div>
    </Drawer>
  )
}
