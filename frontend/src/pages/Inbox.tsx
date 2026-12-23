import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Inbox as InboxIcon, Mail, MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGetPaginated } from '@/lib/api'
import { fetchLead } from '@/features/leads'
import { LeadMessaging } from '@/components/email/LeadMessaging'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { Button, Card, Drawer, EmptyState, ErrorState, Input, PageHeader, Pagination, SkeletonTable } from '@/components/ui'
import type { PaginationMeta } from '@/types/api'
import { cn } from '@/lib/cn'

interface InboxItem {
  lead: { id: string; full_name: string | null }
  owner: string | null
  channel: 'whatsapp' | 'email' | null
  direction: 'inbound' | 'outbound' | null
  awaiting_reply: boolean
  preview: string | null
  at: string | null
}

type Show = 'all' | 'awaiting'
type Channel = 'all' | 'whatsapp' | 'email'
type Who = 'all' | 'mine' | 'unassigned'

const SHOW: Show[] = ['awaiting', 'all']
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

  const [show, setShow] = useState<Show>('awaiting')
  const [channel, setChannel] = useState<Channel>('all')
  const [who, setWho] = useState<Who>('all')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  // The conversation open beside the list: answering does not cost the reader their place in it.
  const [open, setOpen] = useState<InboxItem | null>(null)

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['inbox', show, channel, who, search, page],
    queryFn: () =>
      apiGetPaginated<InboxItem[]>('/inbox', {
        page,
        per_page: 25,
        awaiting: show === 'awaiting' ? 1 : undefined,
        channel: channel === 'all' ? undefined : channel,
        mine: who === 'mine' ? 1 : undefined,
        unassigned: who === 'unassigned' ? 1 : undefined,
        search: search.trim() || undefined,
      }) as Promise<{ data: InboxItem[]; meta: PaginationMeta | undefined }>,
    refetchInterval: 60_000,
  })

  const items = data?.data ?? []

  function choose<T>(setter: (value: T) => void) {
    return (value: T) => {
      setter(value)
      setPage(1)
    }
  }

  const pill = (active: boolean) =>
    cn(
      'rounded-full px-3.5 py-1.5 text-[0.8125rem] font-medium transition-colors',
      active ? 'bg-[var(--color-brand)] text-white' : 'bg-[var(--color-surface-2)] text-[var(--color-ink-2)] hover:bg-[var(--color-line)]',
    )

  return (
    <div>
      <PageHeader title={t('inbox.title')} />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        {SHOW.map((value) => (
          <button key={value} type="button" className={pill(show === value)} onClick={() => choose(setShow)(value)} data-testid={`inbox-show-${value}`}>
            {t(`inbox.show_${value}`)}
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
                <li key={item.lead.id}>
                  <button
                    type="button"
                    onClick={() => setOpen(item)}
                    className="flex w-full items-center gap-3 px-4 py-3 text-start hover:bg-[var(--color-surface-2)]"
                    data-testid="inbox-item"
                  >
                    <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-surface-2)] text-[var(--color-ink-2)]">
                      {item.channel === 'email' ? <Mail className="size-4" /> : <MessageCircle className="size-4" />}
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="flex items-center gap-2">
                        <span className={cn('truncate', item.awaiting_reply ? 'font-semibold' : 'font-medium')}>{item.lead.full_name}</span>
                        {item.awaiting_reply && (
                          <span className="size-2 shrink-0 rounded-full bg-[var(--color-brand)]" aria-label={t('inbox.awaiting')} />
                        )}
                      </span>
                      <span className="block truncate text-[0.8125rem] text-[var(--color-ink-3)]">
                        {item.direction === 'outbound' ? `${t('inbox.you')}: ` : ''}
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
            <Pagination meta={data?.meta} onPageChange={setPage} />
          </>
        )}
      </Card>

      {open && <ThreadDrawer key={open.lead.id} item={open} onClose={() => { setOpen(null); void refetch() }} />}
    </div>
  )
}

function ThreadDrawer({ item, onClose }: { item: InboxItem; onClose: () => void }) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const { data, isError, error, refetch } = useQuery({ queryKey: ['lead', item.lead.id], queryFn: () => fetchLead(item.lead.id) })
  const [channel, setChannel] = useState<'whatsapp' | 'email'>(item.channel ?? 'whatsapp')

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
