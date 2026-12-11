import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Inbox as InboxIcon, Mail, MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGetPaginated } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { Card, EmptyState, ErrorState, Input, PageHeader, Pagination, SkeletonTable } from '@/components/ui'
import type { PaginationMeta } from '@/types/api'
import { cn } from '@/lib/cn'

interface InboxItem {
  lead: { id: string; full_name: string | null }
  channel: 'whatsapp' | 'email' | null
  direction: 'inbound' | 'outbound' | null
  awaiting_reply: boolean
  preview: string | null
  at: string | null
}

type Show = 'all' | 'awaiting'
type Channel = 'all' | 'whatsapp' | 'email'

const SHOW: Show[] = ['awaiting', 'all']
const CHANNELS: Channel[] = ['all', 'whatsapp', 'email']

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
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['inbox', show, channel, search, page],
    queryFn: () =>
      apiGetPaginated<InboxItem[]>('/inbox', {
        page,
        per_page: 25,
        awaiting: show === 'awaiting' ? 1 : undefined,
        channel: channel === 'all' ? undefined : channel,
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
                  <Link
                    to={`/leads/${item.lead.id}`}
                    className="flex items-center gap-3 px-4 py-3 hover:bg-[var(--color-surface-2)]"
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
                    <span className="tabular shrink-0 text-[0.75rem] text-[var(--color-ink-3)]">{formatRelative(item.at, i18n.language)}</span>
                  </Link>
                </li>
              ))}
            </ul>
            <Pagination meta={data?.meta} onPageChange={setPage} />
          </>
        )}
      </Card>
    </div>
  )
}
