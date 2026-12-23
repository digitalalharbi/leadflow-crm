import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useEffect, useRef } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, Check, CircleDot, Inbox as InboxIcon, Mail, MailOpen, MessageCircle, Archive, RotateCcw, Sparkles } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet, apiGetPaginated, apiPost } from '@/lib/api'
import { assignLead, fetchAssignableUsers, fetchLead } from '@/features/leads'
import { OptionChips } from '@/components/boards/FilterChips'
import { StatusBadge } from '@/components/ui/Badge'
import type { LeadStatus } from '@/types/api'
import { LeadMessaging } from '@/components/email/LeadMessaging'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { AutoRepliesDrawer } from '@/components/inbox/AutoRepliesDrawer'
import { InboxBulkBar } from '@/components/inbox/InboxBulkBar'
import { can, useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'
import { useMailboxReturn } from '@/hooks/useMailboxReturn'
import { formatRelative } from '@/lib/format'
import { Button, Card, Drawer, EmptyState, ErrorState, Input, PageHeader, Pagination, SkeletonTable } from '@/components/ui'
import type { PaginationMeta } from '@/types/api'
import { cn } from '@/lib/cn'

interface InboxItem {
  lead: { id: string; full_name: string | null }
  owner: string | null
  owner_id: string | null
  stage: LeadStatus | null
  unread: boolean
  snoozed_until: string | null
  closed: boolean
  channel: 'whatsapp' | 'email' | null
  direction: 'inbound' | 'outbound' | null
  automated?: boolean
  awaiting_reply: boolean
  preview: string | null
  at: string | null
}

type Show = 'all' | 'awaiting' | 'unread'
type Where = 'open' | 'snoozed' | 'closed'
interface Counts { unread: number; awaiting: number; snoozed: number; closed: number }
type Channel = 'all' | 'whatsapp' | 'email'
type Who = 'all' | 'mine' | 'unassigned'

const SHOW: Show[] = ['awaiting', 'unread', 'all']
const CHANNELS: Channel[] = ['all', 'whatsapp', 'email']
const WHO: Who[] = ['all', 'mine', 'unassigned']

/**
 * Every conversation in one list, one row per person.
 *
 * "Waiting for us" is the first choice because it is the one question a rep opens this screen to answer:
 * who wrote last and is still unanswered. Choices are buttons, never a list to pick from.
 */
export function InboxPage() {
  const { t, i18n } = useTranslation()
  const translateError = useApiError()
  useMailboxReturn()

  const [show, setShow] = useState<Show>('awaiting')
  const [channel, setChannel] = useState<Channel>('all')
  const [who, setWho] = useState<Who>('all')
  const [where, setWhere] = useState<Where>('open')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  // The conversation open beside the list: answering does not cost the reader their place in it.
  const [open, setOpen] = useState<InboxItem | null>(null)
  const user = useAuth((s) => s.user)
  const [picked, setPicked] = useState<string[]>([])
  const [autoOpen, setAutoOpen] = useState(false)

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['inbox', show, channel, who, where, search, page],
    queryFn: () =>
      apiGetPaginated<InboxItem[]>('/inbox', {
        page,
        per_page: 25,
        awaiting: show === 'awaiting' ? 1 : undefined,
        unread: show === 'unread' ? 1 : undefined,
        state: where === 'open' ? undefined : where,
        channel: channel === 'all' ? undefined : channel,
        mine: who === 'mine' ? 1 : undefined,
        unassigned: who === 'unassigned' ? 1 : undefined,
        search: search.trim() || undefined,
      }) as Promise<{ data: InboxItem[]; meta: PaginationMeta | undefined }>,
    refetchInterval: 60_000,
  })

  const items = data?.data ?? []
  const counts = useQuery({ queryKey: ['inbox-counts'], queryFn: () => apiGet<Counts>('/inbox/counts'), refetchInterval: 60_000 })

  function choose<T>(setter: (value: T) => void) {
    return (value: T) => {
      setter(value)
      setPage(1)
      // A different list is a different selection: ticks never follow a person to rows they cannot see.
      setPicked([])
    }
  }

  const toggle = (id: string) => setPicked((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]))
  const allShown = items.length > 0 && items.every((item) => picked.includes(item.lead.id))

  const pill = (active: boolean) =>
    cn(
      'rounded-full px-3.5 py-1.5 text-[0.8125rem] font-medium transition-colors',
      active ? 'bg-[var(--color-brand)] text-white' : 'bg-[var(--color-surface-2)] text-[var(--color-ink-2)] hover:bg-[var(--color-line)]',
    )

  return (
    <div>
      <PageHeader
        title={t('inbox.title')}
        actions={can.manageTenant(user) && (
          <Button size="sm" variant="outline" icon={<Sparkles className="size-4" />} onClick={() => setAutoOpen(true)} data-testid="inbox-auto-replies">{t('inbox.auto.title')}</Button>
        )}
      />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        {SHOW.map((value) => (
          <button key={value} type="button" className={pill(show === value)} onClick={() => choose(setShow)(value)} data-testid={`inbox-show-${value}`}>
            {t(`inbox.show_${value}`)}
            {value !== 'all' && counts.data && counts.data[value] > 0 && <span className="tabular ms-1.5 opacity-80">{counts.data[value]}</span>}
          </button>
        ))}
        <span className="mx-1 h-5 w-px bg-[var(--color-line)]" aria-hidden />
        {(['snoozed', 'closed'] as const).map((value) => (
          <button key={value} type="button" className={pill(where === value)} onClick={() => choose(setWhere)(where === value ? 'open' : value)} data-testid={`inbox-where-${value}`}>
            {value === 'snoozed' ? <AlarmClock className="me-1 inline size-3.5" /> : <Archive className="me-1 inline size-3.5" />}
            {t(`inbox.where_${value}`)}
            {counts.data && counts.data[value] > 0 && <span className="tabular ms-1.5 opacity-80">{counts.data[value]}</span>}
          </button>
        ))}
        <span className="mx-1 h-5 w-px bg-[var(--color-line)]" aria-hidden />
        {CHANNELS.map((value) => (
          <button key={value} type="button" className={pill(channel === value)} onClick={() => choose(setChannel)(value)} data-testid={`inbox-channel-${value}`}>
            {t(`inbox.channel_${value}`)}
          </button>
        ))}
        <span className="mx-1 h-5 w-px bg-[var(--color-line)]" aria-hidden />
        {WHO.map((value) => (
          <button key={value} type="button" className={pill(who === value)} onClick={() => choose(setWho)(value)} data-testid={`inbox-who-${value}`}>
            {t(`inbox.who_${value}`)}
          </button>
        ))}
        <div className="ms-auto w-full sm:w-64">
          <Input
            value={search}
            onChange={(event) => choose(setSearch)(event.target.value)}
            placeholder={t('inbox.search')}
            aria-label={t('inbox.search')}
            data-testid="inbox-search"
          />
        </div>
      </div>

      {items.length > 0 && (
        <div className="mb-2 flex justify-end">
          <button type="button" role="checkbox" aria-checked={allShown} onClick={() => setPicked(allShown ? [] : items.map((item) => item.lead.id))} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" data-testid="inbox-select-all">
            {allShown ? t('inbox.bulk.clear') : t('inbox.bulk.selectAll')}
          </button>
        </div>
      )}

      <Card className="overflow-hidden">
        {isError ? (
          <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
        ) : isLoading ? (
          <SkeletonTable rows={6} cols={3} />
        ) : items.length === 0 ? (
          <EmptyState icon={<InboxIcon className="size-6" />} title={t(show === 'awaiting' ? 'inbox.emptyAwaiting' : 'inbox.empty')} />
        ) : (
          <>
            <ul className="divide-y divide-[var(--color-line)]" data-testid="inbox-list">
              {items.map((item) => (
                <li key={item.lead.id} className={cn('flex items-center', picked.includes(item.lead.id) && 'bg-[var(--brand-soft)]')}>
                  <button
                    type="button"
                    role="checkbox"
                    aria-checked={picked.includes(item.lead.id)}
                    aria-label={t('inbox.bulk.select', { name: item.lead.full_name ?? '' })}
                    onClick={() => toggle(item.lead.id)}
                    data-testid="inbox-select"
                    className="grid size-11 shrink-0 place-items-center ps-3"
                  >
                    <span className={cn('grid size-5 place-items-center rounded-full border', picked.includes(item.lead.id) ? 'border-[var(--brand)] bg-[var(--brand)] text-[var(--brand-ink)]' : 'border-[var(--color-line)]')}>
                      {picked.includes(item.lead.id) && <Check className="size-3.5" aria-hidden />}
                    </span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setOpen(item)}
                    className="flex min-w-0 flex-1 items-center gap-3 py-3 pe-4 text-start hover:bg-[var(--color-surface-2)]"
                    data-testid="inbox-item"
                  >
                    <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-surface-2)] text-[var(--color-ink-2)]">
                      {item.channel === 'email' ? <Mail className="size-4" /> : <MessageCircle className="size-4" />}
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="flex items-center gap-2">
                        <span className={cn('truncate', item.unread ? 'font-bold' : item.awaiting_reply ? 'font-semibold' : 'font-medium')}>{item.lead.full_name}</span>
                        {item.unread && <span className="size-2 shrink-0 rounded-full bg-[var(--color-brand)]" aria-label={t('inbox.unread')} data-testid="inbox-unread-dot" />}
                        {item.snoozed_until && <AlarmClock className="size-3.5 shrink-0 text-[var(--color-ink-3)]" aria-label={t('inbox.where_snoozed')} />}
                        {item.stage && <StatusBadge status={item.stage} className="ms-auto !py-0 !text-[0.75rem]" />}
                      </span>
                      <span className="block truncate text-[0.8125rem] text-[var(--color-ink-3)]">
                        {item.direction === 'outbound' ? `${t(item.automated ? 'whatsapp.automated' : 'inbox.you')}: ` : ''}
                        {item.preview}
                      </span>
                    </span>
                    <span className="flex shrink-0 flex-col items-end gap-0.5">
                      <span className="tabular text-[0.75rem] text-[var(--color-ink-3)]">{formatRelative(item.at, i18n.language)}</span>
                      <span className={cn('max-w-28 truncate text-[0.75rem]', item.owner ? 'text-[var(--color-ink-3)]' : 'font-medium text-[var(--color-warning)]')} title={item.owner ?? t('inbox.who_unassigned')}>
                        {item.owner ?? t('inbox.who_unassigned')}
                      </span>
                    </span>
                  </button>
                </li>
              ))}
            </ul>
            <Pagination meta={data?.meta} onPageChange={(next) => { setPage(next); setPicked([]) }} />
          </>
        )}
      </Card>

      {picked.length > 0 && (
        <InboxBulkBar
          ids={picked}
          canAssign={can.assignLeads(user)}
          onClear={() => setPicked([])}
          onDone={() => { setPicked([]); void refetch(); void counts.refetch() }}
        />
      )}
      {autoOpen && <AutoRepliesDrawer onClose={() => setAutoOpen(false)} />}
      {open && <ThreadDrawer key={open.lead.id} item={open} onClose={() => { setOpen(null); void refetch(); void counts.refetch() }} />}
    </div>
  )
}

const SNOOZE = ['hour', 'tomorrow', 'week'] as const

function snoozeUntil(kind: (typeof SNOOZE)[number]): string {
  const at = new Date()
  if (kind === 'hour') at.setHours(at.getHours() + 1)
  else if (kind === 'tomorrow') { at.setDate(at.getDate() + 1); at.setHours(9, 0, 0, 0) }
  else { at.setDate(at.getDate() + 7); at.setHours(9, 0, 0, 0) }
  return at.toISOString()
}

function ThreadDrawer({ item, onClose }: { item: InboxItem; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const { data, isError, error, refetch } = useQuery({ queryKey: ['lead', item.lead.id], queryFn: () => fetchLead(item.lead.id) })
  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, staleTime: 5 * 60_000 })
  const [channel, setChannel] = useState<'whatsapp' | 'email'>(item.channel ?? 'whatsapp')
  const [owner, setOwner] = useState(item.owner_id ?? '')
  const [closed, setClosed] = useState(item.closed)
  const [snoozed, setSnoozed] = useState(Boolean(item.snoozed_until))
  const [unread, setUnread] = useState(false)

  const act = useMutation({
    mutationFn: (body: { action: 'read' | 'unread' | 'snooze' | 'close' | 'reopen'; until?: string }) => apiPost(`/inbox/${item.lead.id}/state`, body),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['inbox-counts'] }),
  })
  const reassign = useMutation({ mutationFn: (to: string) => assignLead(item.lead.id, to || null), onSuccess: (_, to) => setOwner(to) })

  // Opening a conversation reads it, for the person who opened it.
  const marked = useRef(false)
  useEffect(() => {
    if (marked.current) return
    marked.current = true
    act.mutate({ action: 'read' })
  }, [act])

  return (
    <Drawer
      open
      size="lg"
      onClose={onClose}
      testId="inbox-thread"
      title={item.lead.full_name ?? t('inbox.title')}
      footer={(
        <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
          <QualifyChips ids={[item.lead.id]} status={data?.lead.qualification_status} testId="inbox-qualify" />
          <Link to={`/leads/${item.lead.id}`}><Button variant="outline">{t('inbox.openLead')}</Button></Link>
        </div>
      )}
    >
      <div className="mb-3 flex flex-wrap items-center gap-2" data-testid="inbox-actions">
        {item.stage && <StatusBadge status={item.stage} />}
        <OptionChips
          label={t('inbox.reassign')}
          testId="inbox-owner"
          value={owner}
          onChange={(to) => reassign.mutate(to)}
          options={[{ key: '', label: t('inbox.who_unassigned') }, ...(users.data ?? []).map((u) => ({ key: u.id, label: u.name }))]}
        />
      </div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Button
          size="sm"
          variant="outline"
          data-testid="inbox-toggle-unread"
          onClick={() => { act.mutate({ action: unread ? 'read' : 'unread' }); setUnread(!unread) }}
        >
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
                <button
                  key={kind}
                  type="button"
                  data-testid={`inbox-snooze-${kind}`}
                  onClick={() => { act.mutate({ action: 'snooze', until: snoozeUntil(kind) }); setSnoozed(true) }}
                  className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]"
                >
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
      {isError ? (
        <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
      ) : data ? (
        <LeadMessaging lead={data.lead} channel={channel} onChannel={setChannel} />
      ) : (
        <SkeletonTable rows={4} cols={1} />
      )}
    </Drawer>
  )
}
