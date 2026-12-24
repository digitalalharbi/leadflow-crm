import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, CalendarClock, Check, CheckSquare, ChevronsDown, Clock, Flame, MessageCircle, Phone, PhoneCall, Sun } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { OptionChips } from '@/components/boards/FilterChips'
import { Card, ErrorState, PageHeader, Skeleton } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { formatClock, formatDue, whatsappLink } from '@/lib/format'
import { useUi } from '@/stores/ui'
import {
  countText, doneItem, fetchBoard, postponeItem, postponeTo,
  type Board, type BoardItem, type BoardLoad, type PostponeKey, type Urgency,
} from '@/features/taskBoard'

const LANES: { key: Urgency; Icon: typeof AlarmClock; tone: string }[] = [
  { key: 'overdue', Icon: AlarmClock, tone: 'var(--color-danger)' },
  { key: 'today', Icon: Sun, tone: 'var(--brand)' },
  { key: 'upcoming', Icon: CalendarClock, tone: 'var(--color-ink-muted)' },
]

const POSTPONE: PostponeKey[] = ['hour', 'tomorrow', 'three', 'week']

/** Calls and tasks with a due time, by urgency, with one tap to finish or move each. Reads the same data the follow-ups and tasks screens write. */
export function TasksBoardPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [person, setPerson] = useState('')
  const [picked, setPicked] = useState<Urgency | null>(null)
  const [expanded, setExpanded] = useState<Urgency[]>([])

  const key = ['task-board', person, expanded.join(',')]
  const { data, isLoading, isError, error, refetch } = useQuery({ queryKey: key, queryFn: () => fetchBoard(person || undefined, expanded), refetchInterval: 60_000 })

  // On a phone one lane shows at a time: the one the person chose, else the most urgent one that has work.
  const active: Urgency = picked ?? LANES.find(({ key: lane }) => (data?.counts[lane] ?? 0) > 0)?.key ?? 'today'

  const refresh = () => {
    for (const k of ['task-board', 'follow-up-counts', 'follow-ups', 'tasks', 'dashboard', 'lead']) void queryClient.invalidateQueries({ queryKey: [k] })
  }

  /** The card leaves at once; the server answer then confirms it (or puts it back on error). */
  const leave = (item: BoardItem) => {
    queryClient.setQueryData<Board>(key, (old) => old && {
      ...old,
      items: old.items.filter((i) => i.id !== item.id),
      counts: { ...old.counts, [item.bucket]: Math.max(0, old.counts[item.bucket] - 1) },
    })
  }

  const done = useMutation({
    mutationFn: doneItem,
    onMutate: leave,
    onSuccess: () => toast(t('taskBoard.doneMsg'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
    onSettled: refresh,
  })

  const postpone = useMutation({
    mutationFn: ({ item, when }: { item: BoardItem; when: PostponeKey }) => postponeItem(item, postponeTo(when)),
    onMutate: ({ item }) => leave(item),
    onSuccess: () => toast(t('taskBoard.movedMsg'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
    onSettled: refresh,
  })

  return (
    <>
      <PageHeader title={t('taskBoard.title')} />

      {data?.load && data.load.length > 0 && <LoadStrip load={data.load} value={person} onChange={setPerson} />}

      <OptionChips
        className="mb-3 lg:hidden"
        label={t('taskBoard.title')}
        testId="lane-switch"
        value={active}
        onChange={(lane) => setPicked(lane as Urgency)}
        options={LANES.map(({ key: lane }) => ({ key: lane, label: `${t(`taskBoard.${lane}`)} ${countText(data?.counts[lane])}` }))}
      />

      {isError ? (
        <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
      ) : (
        <div className="grid grid-cols-1 gap-3 lg:grid-cols-3" data-testid="task-board">
          {LANES.map(({ key: lane, Icon, tone }) => {
            const items = (data?.items ?? []).filter((i) => i.bucket === lane)

            return (
              <section key={lane} data-testid={`lane-${lane}`} className={cn('min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface-sunken)] p-2', lane !== active && 'hidden lg:block')}>
                <header className="mb-2 flex items-center gap-2 px-2 pt-1">
                  <Icon className="size-4 shrink-0" style={{ color: tone }} aria-hidden />
                  <h2 className="t-section-title flex-1">{t(`taskBoard.${lane}`)}</h2>
                  {data?.more[lane] && (
                    <button type="button" data-testid={`more-${lane}`} title={t('taskBoard.all')} aria-label={t('taskBoard.all')} onClick={() => setExpanded((e) => (e.includes(lane) ? e : [...e, lane]))} className="pressable text-[var(--color-ink-subtle)] hover:text-[var(--brand)]">
                      <ChevronsDown className="size-4" aria-hidden />
                    </button>
                  )}
                  <span data-testid={`count-${lane}`} className="tabular rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold text-white" style={{ background: tone }}>
                    {countText(data?.counts[lane])}
                  </span>
                </header>

                <ul className="space-y-2">
                  {isLoading && [0, 1].map((n) => <li key={n}><Skeleton className="h-24 w-full" /></li>)}
                  {items.map((item) => (
                    <BoardCard key={`${item.kind}-${item.id}`} item={item} onDone={() => done.mutate(item)} onPostpone={(when) => postpone.mutate({ item, when })} />
                  ))}
                  {!isLoading && items.length === 0 && (
                    <li className="grid place-items-center py-6 text-[var(--color-ink-subtle)]" title={t('taskBoard.clear')}>
                      <Check className="size-5" aria-hidden />
                    </li>
                  )}
                </ul>
              </section>
            )
          })}
        </div>
      )}
    </>
  )
}

/** Each person's open work as one chip with a late / today / later bar: choosing a person narrows the board to them. */
function LoadStrip({ load, value, onChange }: { load: BoardLoad[]; value: string; onChange: (id: string) => void }) {
  const { t } = useTranslation()

  return (
    <Card className="mb-3 flex flex-wrap items-center gap-2 p-2.5" data-testid="load-strip">
      <Hint text={t('taskBoard.loadHint')} />
      {load.map((p) => {
        const total = p.overdue + p.today + p.upcoming
        const part = (n: number) => (total > 0 ? `${(n / total) * 100}%` : '0%')

        return (
          <button
            key={p.id}
            type="button"
            aria-pressed={value === p.id}
            title={`${p.name} · ${t('taskBoard.overdue')} ${p.overdue} · ${t('taskBoard.today')} ${p.today} · ${t('taskBoard.upcoming')} ${p.upcoming}`}
            data-testid={`load-${p.id}`}
            onClick={() => onChange(value === p.id ? '' : p.id)}
            className={cn(
              'pressable flex min-w-[8rem] max-w-56 flex-1 flex-col gap-1 rounded-[var(--radius-control)] px-3 py-1.5 text-start transition-colors',
              value === p.id ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink)]',
            )}
          >
            <span className="flex items-center justify-between gap-2">
              <span className="truncate text-[0.875rem] font-medium">{p.name}</span>
              <span className="tabular text-[0.8125rem] font-semibold">{total > 0 ? total : '—'}</span>
            </span>
            <span className="flex h-1.5 w-full overflow-hidden rounded-full bg-black/10" aria-hidden>
              <span style={{ width: part(p.overdue), background: 'var(--color-danger)' }} />
              <span style={{ width: part(p.today), background: 'var(--color-warning, #d99a1b)' }} />
              <span style={{ width: part(p.upcoming), background: 'var(--color-ink-subtle)' }} />
            </span>
          </button>
        )
      })}
    </Card>
  )
}

function BoardCard({ item, onDone, onPostpone }: { item: BoardItem; onDone: () => void; onPostpone: (when: PostponeKey) => void }) {
  const { t, i18n } = useTranslation()
  const [moving, setMoving] = useState(false)
  const late = item.bucket === 'overdue'
  const Kind = item.kind === 'follow_up' ? PhoneCall : CheckSquare
  const name = item.lead?.name ?? null
  const heading = item.title ?? name ?? '—'

  return (
    <li data-testid="board-card" data-kind={item.kind} className="rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]">
      <div className="flex items-start gap-2.5">
        <span title={t(`taskBoard.kind.${item.kind}`)} className="mt-0.5 grid size-7 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]">
          <Kind className="size-3.5" aria-hidden />
        </span>

        <div className="min-w-0 flex-1">
          {item.lead ? (
            <Link to={`/leads/${item.lead.id}`} title={heading} className="block truncate font-medium hover:text-[var(--brand)]">{heading}</Link>
          ) : (
            <p title={heading} className="truncate font-medium">{heading}</p>
          )}
          {item.title && name && <p className="t-caption truncate" title={name}>{name}</p>}
          {(item.priority === 'urgent' || item.priority === 'high' || item.lead?.temperature === 'hot') && (
            <p className="mt-0.5 flex items-center gap-1.5 text-[0.8125rem]" data-testid="board-flags">
              {(item.priority === 'urgent' || item.priority === 'high') && (
                <span title={t(`tasks.priorities.${item.priority}`)} className="rounded-full px-1.5 font-medium" style={{ color: 'var(--color-danger)', background: 'color-mix(in srgb, var(--color-danger) 10%, transparent)' }}>{t(`tasks.priorities.${item.priority}`)}</span>
              )}
              {item.lead?.temperature === 'hot' && <Flame className="size-3.5 text-[var(--color-danger)]" aria-label={t('taskBoard.hot')} />}
            </p>
          )}
          {item.note && <p className="t-caption truncate text-[var(--color-ink-subtle)]" title={item.note}>{item.note}</p>}
        </div>

        <span
          className={cn('tabular inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium', late ? 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]' : 'bg-[var(--color-surface-sunken)] text-[var(--color-ink-muted)]')}
          title={item.due_at ? formatClock(item.due_at) : undefined}
        >
          <Clock className="size-3" aria-hidden />
          {item.due_at ? formatDue(item.due_at, i18n.language, late) : '—'}
        </span>
      </div>

      <div className="mt-2.5 flex items-center gap-1.5">
        {item.lead?.phone && (
          <a href={`tel:${item.lead.phone}`} aria-label={t('leads.call')} title={t('leads.call')} className="pressable grid size-9 place-items-center rounded-[var(--radius-control)] border border-[var(--color-line)] text-[var(--color-ink-muted)] hover:text-[var(--brand)]">
            <Phone className="size-4" aria-hidden />
          </a>
        )}
        {item.lead?.whatsapp && (
          <a href={whatsappLink(item.lead.whatsapp) ?? '#'} target="_blank" rel="noreferrer" aria-label={t('leads.whatsapp')} title={t('leads.whatsapp')} className="pressable grid size-9 place-items-center rounded-[var(--radius-control)] border border-[var(--color-line)] text-[var(--color-ink-muted)] hover:text-[var(--color-status-won)]">
            <MessageCircle className="size-4" aria-hidden />
          </a>
        )}
        <span className="flex-1" />
        <button type="button" aria-pressed={moving} aria-label={t('taskBoard.postpone')} title={t('taskBoard.postpone')} data-testid="board-postpone" onClick={() => setMoving((v) => !v)}
          className={cn('pressable grid size-9 place-items-center rounded-[var(--radius-control)] border border-[var(--color-line)]', moving ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : 'text-[var(--color-ink-muted)]')}>
          <AlarmClock className="size-4" aria-hidden />
        </button>
        <button type="button" aria-label={t('taskBoard.done')} title={t('taskBoard.done')} data-testid="board-done" onClick={onDone}
          className="pressable grid size-9 place-items-center rounded-[var(--radius-control)] bg-[var(--brand)] text-[var(--brand-contrast)]">
          <Check className="size-4" aria-hidden />
        </button>
      </div>

      {moving && (
        <OptionChips
          className="mt-2"
          label={t('taskBoard.postpone')}
          testId="board-postpone-times"
          value=""
          onChange={(when) => { setMoving(false); onPostpone(when as PostponeKey) }}
          options={POSTPONE.map((p) => ({ key: p, label: t(`taskBoard.when.${p}`) }))}
        />
      )}
    </li>
  )
}
