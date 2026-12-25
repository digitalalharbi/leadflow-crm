import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, Archive, ArrowLeft, ArrowRight, CircleDot, MailOpen, PanelRight, RotateCcw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiPost } from '@/lib/api'
import { fetchLead } from '@/features/leads'
import type { InboxChannel, InboxItem } from '@/features/inbox'
import { ReplyComposer } from '@/components/inbox/ReplyComposer'
import { ContactTimeline } from '@/components/inbox/ContactTimeline'
import { Button, ErrorState, SkeletonTable } from '@/components/ui'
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
 * One conversation, whole: the thread of both channels, the single reply composer, and what can be done with it
 * without leaving — read, put aside, close. Who the person is and how to hand them on is the context panel beside it.
 * Opening it reads it, for the person who opened it. On a phone the back arrow returns to the list exactly as it was.
 */
export function ThreadPanel({ item, templates = false, onBack, onContext }: { item: InboxItem; templates?: boolean; onBack: () => void; onContext: () => void }) {
  const { t, i18n } = useTranslation()
  const Back = i18n.dir() === 'rtl' ? ArrowRight : ArrowLeft
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const lead = useQuery({ queryKey: ['lead', item.lead.id], queryFn: () => fetchLead(item.lead.id) })
  const [channel, setChannel] = useState<InboxChannel>(item.channel ?? 'whatsapp')
  const [closed, setClosed] = useState(item.closed)
  const [snoozed, setSnoozed] = useState(Boolean(item.snoozed_until))
  const [unread, setUnread] = useState(false)

  const act = useMutation({
    mutationFn: (body: { action: 'read' | 'unread' | 'snooze' | 'close' | 'reopen'; until?: string }) => apiPost(`/inbox/${item.lead.id}/state`, body),
    onSuccess: () => { void queryClient.invalidateQueries({ queryKey: ['inbox-counts'] }); void queryClient.invalidateQueries({ queryKey: ['communications-centre'] }) },
  })

  const marked = useRef(false)
  useEffect(() => {
    if (marked.current) return
    marked.current = true
    act.mutate({ action: 'read' })
  }, [act])

  return (
    <section className="flex h-full min-w-0 flex-col gap-3 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid="inbox-thread">
      <header className="flex min-w-0 items-center gap-2">
        <button type="button" onClick={onBack} className="pressable grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] lg:hidden" aria-label={t('common.back')} data-testid="inbox-back"><Back className="size-4" aria-hidden /></button>
        <h2 className="min-w-0 flex-1 truncate text-[1.0625rem] font-extrabold" title={item.lead.full_name ?? undefined}>{item.lead.full_name ?? t('inbox.title')}</h2>
        <button type="button" onClick={onContext} className="pressable grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] lg:hidden" aria-label={t('inbox.context')} title={t('inbox.context')} data-testid="inbox-context-open"><PanelRight className="size-4" aria-hidden /></button>
      </header>

      <div className="flex flex-wrap items-center gap-2" data-testid="inbox-actions">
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

      <div className="min-h-0 flex-1 overflow-y-auto">
        <ContactTimeline leadId={item.lead.id} live />
      </div>

      <div className="border-t border-[var(--color-line)] pt-3">
        {lead.isError ? (
          <ErrorState message={translateError(lead.error)} onRetry={() => void lead.refetch()} />
        ) : lead.data ? (
          <ReplyComposer lead={lead.data.lead} channel={channel} onChannel={setChannel} autoTemplates={templates} />
        ) : (
          <SkeletonTable rows={2} cols={1} />
        )}
      </div>
    </section>
  )
}
