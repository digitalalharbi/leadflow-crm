import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { AlarmClock, Archive, ShieldCheck, Inbox as InboxIcon, Mail, MessageCircle, Sparkles, SlidersHorizontal } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGetPaginated } from '@/lib/api'
import { AutoRepliesDrawer } from '@/components/inbox/AutoRepliesDrawer'
import { InboxBulkBar } from '@/components/inbox/InboxBulkBar'
import { NeedsAssignmentBoard } from '@/components/inbox/NeedsAssignmentBoard'
import { ThreadCard } from '@/components/inbox/ThreadCard'
import { ContextPanel } from '@/components/inbox/ContextPanel'
import { ThreadPanel } from '@/components/inbox/ThreadPanel'
import { OptionChips } from '@/components/boards/FilterChips'
import { projectListQuery } from '@/features/leads'
import { fetchInboxCounts, inboxParams, type ChannelKey, type PeriodKey, type InboxItem, type InboxSelection, type ShowKey, type WhereKey, type WhoKey } from '@/features/inbox'
import { can, useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'
import { Button, EmptyState, ErrorState, Input, Pagination, SkeletonTable } from '@/components/ui'
import type { PaginationMeta } from '@/types/api'
import { cn } from '@/lib/cn'

const SHOW: ShowKey[] = ['awaiting', 'soon', 'late', 'unread', 'all']
const WHERE: WhereKey[] = ['open', 'snoozed', 'closed']
const CHANNELS: ChannelKey[] = ['all', 'whatsapp', 'email']
const WHO: WhoKey[] = ['all', 'mine', 'unassigned']
const PERIODS: PeriodKey[] = ['', '7', '30', '90']

const pill = (active: boolean) =>
  cn(
    'pressable inline-flex items-center gap-1.5 rounded-full px-3.5 py-1.5 text-[0.8125rem] font-medium transition-colors',
    active ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
  )
// A number the server has not answered yet is a dash, never a zero.
const num = (value: number | undefined) => <span className="tabular opacity-80" data-testid="inbox-chip-count">{value ?? '—'}</span>

/**
 * Every conversation as a card on one board, one card per person.
 *
 * "Waiting for us" comes first because it is the one question a rep opens this screen to answer. Every row of chips
 * is a set of buttons, never a list to pick from, and each chip's number is the length of the list it opens: the
 * server counts it with the same filters the list uses.
 */
export function ConversationsBoard() {
  const { t, i18n } = useTranslation()
  const translateError = useApiError()

  // The selection lives in the address, so a card on the centre can open exactly the list it counted, and a list can be shared.
  const [params, setParams] = useSearchParams()
  const pick = <T extends string>(key: string, allowed: readonly T[], fallback: T): T => (allowed as readonly string[]).includes(params.get(key) ?? '') ? (params.get(key) as T) : fallback
  const [filtersOpen, setFiltersOpen] = useState(false)
  const [search, setSearch] = useState('')
  const sel: InboxSelection = { show: pick('show', SHOW, 'awaiting'), where: pick('where', WHERE, 'open'), channel: pick('channel', CHANNELS, 'all'), who: pick('who', WHO, 'all'), search, project: params.get('project') ?? '', owner: params.get('owner') ?? '', period: pick('period', PERIODS, '') }
  const projects = useQuery(projectListQuery)
  const [page, setPage] = useState(1)
  // The conversation open beside the board: answering does not cost the reader their place in it.
  const [open, setOpen] = useState<{ item: InboxItem; templates: boolean } | null>(null)
  // On a phone the open conversation is one of three steps; on a desktop all three sit side by side.
  const [step, setStep] = useState<'thread' | 'context'>('thread')
  const user = useAuth((s) => s.user)
  const [picked, setPicked] = useState<string[]>([])
  const [autoOpen, setAutoOpen] = useState(false)

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['inbox', sel, page],
    queryFn: () => apiGetPaginated<InboxItem[]>('/inbox', { page, per_page: 24, ...inboxParams(sel) }) as Promise<{ data: InboxItem[]; meta: PaginationMeta | undefined }>,
    refetchInterval: 60_000,
  })
  const counts = useQuery({ queryKey: ['inbox-counts', sel], queryFn: () => fetchInboxCounts(sel), refetchInterval: 60_000 })

  const items = data?.data ?? []

  function choose(change: Partial<InboxSelection>) {
    const next = { ...sel, ...change }
    const defaults = { show: 'awaiting', where: 'open', channel: 'all', who: 'all' } as const
    setParams((current) => {
      const out = new URLSearchParams(current)
      for (const key of ['show', 'where', 'channel', 'who'] as const) {
        if (next[key] === defaults[key]) out.delete(key)
        else out.set(key, next[key])
      }
      for (const key of ['project', 'owner', 'period'] as const) {
        if (next[key]) out.set(key, next[key] as string)
        else out.delete(key)
      }
      return out
    }, { replace: true })
    if (change.search !== undefined) setSearch(change.search)
    setPage(1)
    // A different list is a different selection: ticks never follow a person to cards they cannot see.
    setPicked([])
  }

  const toggle = (id: string) => setPicked((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]))
  const allShown = items.length > 0 && items.every((item) => picked.includes(item.lead.id))
  const refresh = () => { void refetch(); void counts.refetch() }

  const divider = <span className="mx-1 hidden h-5 w-px bg-[var(--color-line)] sm:block" aria-hidden />

  return (
    <div data-testid="conversations-board">
      {can.manageTenant(user) && (
        <div className="mb-2 flex justify-end">
          <Button size="sm" variant="outline" icon={<Sparkles className="size-4" />} onClick={() => setAutoOpen(true)} data-testid="inbox-auto-replies">{t('inbox.auto.title')}</Button>
        </div>
      )}

      <NeedsAssignmentBoard />

      <div className="mb-2 flex flex-wrap items-center gap-1.5 md:mb-4 md:gap-2" data-testid="inbox-chips">
        {SHOW.map((value) => (
          <button key={value} type="button" className={pill(sel.show === value)} onClick={() => choose({ show: value })} data-testid={`inbox-show-${value}`}>
            {t(`inbox.show_${value}`)}
            {num(counts.data?.show[value])}
          </button>
        ))}
        {(counts.data?.approvals ?? 0) > 0 && (
          <Link to="/inbox?tab=approvals" className={pill(false)} title={t('inbox.approvalsChip')} data-testid="inbox-approvals-chip">
            <ShieldCheck className="size-4" aria-hidden />
            {t('inbox.approvalsChip')}
            {num(counts.data?.approvals)}
          </Link>
        )}
        <button type="button" className={cn(pill(filtersOpen), 'md:hidden')} onClick={() => setFiltersOpen((v) => !v)} aria-expanded={filtersOpen} data-testid="inbox-filters-toggle">
          <SlidersHorizontal className="size-3.5" aria-hidden />
          {t('inbox.filters')}
        </button>
        <div className={cn('flex-wrap items-center gap-2', filtersOpen ? 'flex w-full' : 'hidden md:contents')} data-testid="inbox-filter-groups">
        {divider}
        {WHERE.filter((value) => value !== 'open').map((value) => (
          <button key={value} type="button" className={pill(sel.where === value)} onClick={() => choose({ where: sel.where === value ? 'open' : value })} data-testid={`inbox-where-${value}`}>
            {value === 'snoozed' ? <AlarmClock className="size-3.5" aria-hidden /> : <Archive className="size-3.5" aria-hidden />}
            {t(`inbox.where_${value}`)}
            {num(counts.data?.where[value])}
          </button>
        ))}
        {divider}
        {CHANNELS.map((value) => (
          <button key={value} type="button" className={pill(sel.channel === value)} onClick={() => choose({ channel: value })} data-testid={`inbox-channel-${value}`}>
            {value === 'whatsapp' && <MessageCircle className="size-3.5" aria-hidden />}
            {value === 'email' && <Mail className="size-3.5" aria-hidden />}
            {t(`inbox.channel_${value}`)}
            {num(counts.data?.channel[value])}
          </button>
        ))}
        {divider}
        {WHO.map((value) => (
          <button key={value} type="button" className={pill(sel.who === value)} onClick={() => choose({ who: value })} data-testid={`inbox-who-${value}`}>
            {t(`inbox.who_${value}`)}
            {num(counts.data?.who[value])}
          </button>
        ))}
        {(projects.data?.length ?? 0) > 1 && (
          <OptionChips
            label={t('inbox.project')}
            testId="inbox-project"
            value={sel.project ?? ''}
            onChange={(key) => choose({ project: key })}
            options={[{ key: '', label: t('inbox.allProjects') }, ...(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))]}
          />
        )}
        {(counts.data?.owners?.length ?? 0) > 1 && (
          <OptionChips
            label={t('inbox.owner')}
            testId="inbox-owner"
            value={sel.owner ?? ''}
            onChange={(key) => choose({ owner: key })}
            options={[{ key: '', label: t('inbox.allOwners') }, ...(counts.data?.owners ?? []).map((o) => ({ key: o.id, label: `${o.name} ${o.n}` }))]}
          />
        )}
        <OptionChips
          label={t('inbox.period')}
          testId="inbox-period"
          value={sel.period ?? ''}
          onChange={(key) => choose({ period: key as PeriodKey })}
          options={PERIODS.map((key) => ({ key, label: key ? t('inbox.lastDays', { n: key }) : t('inbox.anyTime') }))}
        />
        </div>
        <div className="ms-auto min-w-0 flex-1 sm:w-64 sm:flex-none">
          <Input value={sel.search} onChange={(event) => choose({ search: event.target.value })} placeholder={t('inbox.search')} aria-label={t('inbox.search')} data-testid="inbox-search" />
        </div>
      </div>

      {items.length > 0 && (
        <div className="mb-1 flex justify-end md:mb-2">
          <button type="button" role="checkbox" aria-checked={allShown} onClick={() => setPicked(allShown ? [] : items.map((item) => item.lead.id))} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" data-testid="inbox-select-all">
            {allShown ? t('inbox.bulk.clear') : t('inbox.bulk.selectAll')}
          </button>
        </div>
      )}

      <div className="lg:grid lg:grid-cols-[minmax(18rem,23rem)_minmax(0,1fr)_minmax(16rem,19rem)] lg:items-start lg:gap-3" data-testid="inbox-split">
        <div className={cn('min-w-0 lg:max-h-[calc(100dvh-15rem)] lg:overflow-y-auto lg:pe-1', open && 'max-lg:hidden')} data-testid="inbox-list-pane" data-scroll-area>
      {isError ? (
        <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
      ) : isLoading ? (
        <SkeletonTable rows={6} cols={3} />
      ) : items.length === 0 ? (
        <EmptyState icon={<InboxIcon className="size-6" />} title={t(sel.show === 'awaiting' ? 'inbox.emptyAwaiting' : 'inbox.empty')} />
      ) : (
        <>
          <ul className="grid grid-cols-1 gap-1.5 md:gap-3 max-lg:sm:grid-cols-2" data-testid="inbox-list">
            {items.map((item) => (
              <li key={item.lead.id} className="flex min-w-0 [&>article]:w-full">
                <ThreadCard
                  item={item}
                  picked={picked.includes(item.lead.id)}
                  canAssign={can.assignLeads(user)}
                  i18nLang={i18n.language}
                  onPick={() => toggle(item.lead.id)}
                  onOpen={(templates) => { setOpen({ item, templates }); setStep('thread') }}
                />
              </li>
            ))}
          </ul>
          <Pagination meta={data?.meta} onPageChange={(next) => { setPage(next); setPicked([]) }} />
        </>
      )}

        </div>
        {open ? (
          <>
            <div className={cn('min-w-0 lg:sticky lg:top-2 lg:h-[calc(100dvh-15rem)]', step === 'context' && 'max-lg:hidden')}>
              <ThreadPanel key={open.item.lead.id} item={open.item} templates={open.templates} onBack={() => { setOpen(null); refresh() }} onContext={() => setStep('context')} />
            </div>
            <div className={cn('min-w-0 lg:sticky lg:top-2 lg:h-[calc(100dvh-15rem)]', step === 'thread' && 'max-lg:hidden')}>
              <ContextPanel key={open.item.lead.id} item={open.item} onBack={() => setStep('thread')} />
            </div>
          </>
        ) : (
          <div className="col-span-2 hidden h-[calc(100dvh-15rem)] place-items-center rounded-[var(--radius-card)] border border-dashed border-[var(--color-line)] text-[var(--color-ink-subtle)] lg:grid" data-testid="inbox-pick">
            <span className="flex items-center gap-2"><InboxIcon className="size-5" aria-hidden />{t('inbox.pick')}</span>
          </div>
        )}
      </div>

      {picked.length > 0 && (
        <InboxBulkBar ids={picked} canAssign={can.assignLeads(user)} onClear={() => setPicked([])} onDone={() => { setPicked([]); refresh() }} />
      )}
      {autoOpen && <AutoRepliesDrawer onClose={() => setAutoOpen(false)} />}
    </div>
  )
}
