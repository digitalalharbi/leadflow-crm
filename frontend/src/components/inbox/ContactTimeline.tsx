import { useState } from 'react'
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { Lock, Send, Zap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { ThreadBubble } from '@/components/inbox/ThreadBubbles'
import { Button, ErrorState, SkeletonTable, Textarea } from '@/components/ui'
import { fetchTimeline, TIMELINE_KINDS, type TimelineItem, type TimelineKind } from '@/features/communications'
import { addLeadNote } from '@/features/leads'
import { retryLeadMessage } from '@/features/sendSafety'
import { useApiError } from '@/hooks/useApiError'
import { formatDateTime } from '@/lib/format'
import { useUi } from '@/stores/ui'

/** Every key a change to this person's conversation makes stale: the timeline, the per-channel lists and the inbox board. */
const STALE = ['lead-timeline', 'lead-messages', 'inbox', 'inbox-counts'] as const

/**
 * One person, one timeline: WhatsApp, email and the team's own notes in the order they happened.
 *
 * The chips are the channels, each with the number of rows it opens (counted by the server with the same filter).
 * A note is drawn apart — a lock, a different fill — so nobody mistakes it for something the customer can read.
 */
export function ContactTimeline({ leadId, live = false }: { leadId: string; live?: boolean }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)
  const [kind, setKind] = useState<TimelineKind>('all')
  const [note, setNote] = useState('')

  const feed = useInfiniteQuery({
    queryKey: ['lead-timeline', leadId, kind],
    queryFn: ({ pageParam }) => fetchTimeline(leadId, kind, pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.has_more ? last.meta.page + 1 : undefined),
    refetchInterval: live ? 20_000 : false,
  })

  const refresh = () => { for (const key of STALE) void queryClient.invalidateQueries({ queryKey: [key] }) }

  const save = useMutation({
    mutationFn: () => addLeadNote(leadId, note.trim()),
    onSuccess: () => { setNote(''); refresh() },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const retry = useMutation({
    mutationFn: (messageId: string) => retryLeadMessage(leadId, messageId),
    onSuccess: ({ message }) => {
      refresh()
      if (message.status === 'failed') toast(message.failure_reason ?? t('whatsapp.status.failed'), 'error')
      else toast(t('sendSafety.retried'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const counts = feed.data?.pages[0]?.counts
  // Newest first from the server; a conversation reads oldest first.
  const items = (feed.data?.pages.flatMap((p) => p.items) ?? []).toReversed()

  return (
    <div className="space-y-3" data-testid="contact-timeline">
      <OptionChips
        label={t('timeline.title')}
        testId="timeline-kind"
        value={kind}
        onChange={(key) => setKind(key as TimelineKind)}
        options={TIMELINE_KINDS.map((key) => ({ key, label: `${t(`timeline.kind.${key}`)} ${counts ? counts[key] : '—'}` }))}
      />

      {feed.isError ? (
        <ErrorState message={translateError(feed.error)} onRetry={() => void feed.refetch()} />
      ) : feed.isPending ? (
        <SkeletonTable rows={3} cols={1} />
      ) : (
        <>
          {feed.hasNextPage && (
            <div className="text-center">
              <Button size="sm" variant="outline" loading={feed.isFetchingNextPage} onClick={() => void feed.fetchNextPage()} data-testid="timeline-earlier">{t('timeline.earlier')}</Button>
            </div>
          )}
          {items.length === 0 ? (
            <p className="py-4 text-center text-[0.9375rem] text-[var(--color-ink-subtle)]" data-testid="timeline-empty">—</p>
          ) : (
            <ul className="space-y-2" data-testid="timeline-list">
              {items.map((item) => <Row key={rowKey(item)} item={item} onRetry={(id) => retry.mutate(id)} retrying={retry.isPending ? retry.variables : null} />)}
            </ul>
          )}
        </>
      )}

      <form
        className="flex items-end gap-2 border-t border-[var(--color-line)] pt-3"
        onSubmit={(e) => { e.preventDefault(); if (note.trim()) save.mutate() }}
        data-testid="timeline-note-form"
      >
        <Lock className="mb-3 size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-label={t('timeline.internal')} />
        <Textarea
          rows={1}
          value={note}
          onChange={(e) => setNote(e.target.value)}
          placeholder={t('timeline.notePlaceholder')}
          aria-label={t('timeline.notePlaceholder')}
          maxLength={5000}
          data-testid="timeline-note-input"
          className="min-w-0 flex-1"
        />
        <Button type="submit" size="sm" icon={<Send className="size-4" aria-hidden />} loading={save.isPending} disabled={!note.trim()} data-testid="timeline-note-save">{t('timeline.addNote')}</Button>
      </form>
    </div>
  )
}

const rowKey = (item: TimelineItem) => (item.type === 'note' ? `n-${item.note.id}` : item.type === 'action' ? `a-${item.activity.id}` : `m-${item.message.id}`)

function Row({ item, onRetry, retrying }: { item: TimelineItem; onRetry: (messageId: string) => void; retrying: string | null }) {
  const { t } = useTranslation()

  if (item.type === 'action') {
    const a = item.activity
    return (
      <li className="flex justify-center" data-testid="timeline-action">
        <p className="flex w-full max-w-[92%] items-center gap-1.5 rounded-[var(--radius-panel)] border border-dashed border-[var(--color-line)] px-3 py-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]">
          <Zap className="size-3 shrink-0" aria-hidden />
          <span className="min-w-0 flex-1 truncate">{a.description ?? t(`activity.${a.type}`, { defaultValue: a.type })}</span>
          <span className="tabular shrink-0 text-[var(--color-ink-subtle)]">{formatDateTime(item.at)}</span>
        </p>
      </li>
    )
  }

  if (item.type === 'note') {
    return (
      <li className="flex justify-center" data-testid="timeline-note">
        <div className="w-full max-w-[92%] rounded-[var(--radius-panel)] bg-[color-mix(in_srgb,var(--color-warning)_10%,transparent)] px-3 py-2 text-sm">
          <p className="whitespace-pre-wrap break-words">{item.note.body}</p>
          <p className="mt-1 flex items-center gap-1.5 text-[0.75rem] text-[var(--color-ink-subtle)]">
            <Lock className="size-3" aria-label={t('timeline.internal')} />
            {item.note.user?.name && <span className="truncate">{item.note.user.name}</span>}
            <span className="tabular">{formatDateTime(item.at)}</span>
          </p>
        </div>
      </li>
    )
  }

  const outbound = item.message.direction === 'outbound'
  return (
    <li className={outbound ? 'flex justify-start' : 'flex justify-end'} data-testid={`thread-${item.message.direction}`}>
      <ThreadBubble message={item.message} onRetry={(m) => onRetry(m.id)} retrying={retrying} />
    </li>
  )
}
