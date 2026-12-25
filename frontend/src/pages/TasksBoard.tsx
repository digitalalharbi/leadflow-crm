import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, CalendarClock, Hourglass, Target, UserRoundPlus, Check, CheckSquare, ChevronsDown, Clock, Flame, MessageCircle, Phone, PhoneCall, Sun } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { OptionChips } from '@/components/boards/FilterChips'
import { BoardCard, BoardGrid, Card, ErrorState, PageHeader, Skeleton } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { formatClock, formatDue, whatsappLink } from '@/lib/format'
import { useUi } from '@/stores/ui'
import { apiPatch } from '@/lib/api'
import { SNOOZE_REASONS } from '@/features/myDay'
import {
  countText, doneItem, fetchBoard, postponeItem, postponeTo,
  type Board, type BoardItem, type BoardLoad, type BoardSummary, type PostponeKey, type Urgency,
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
    mutationFn: ({ item, when, reason }: { item: BoardItem; when: PostponeKey; reason?: string }) => postponeItem(item, postponeTo(when), reason),
    onMutate: ({ item }) => leave(item),
    onSuccess: () => toast(t('taskBoard.movedMsg'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
    onSettled: refresh,
  })

  // The server decides who may hand work to whom (a rep cannot, a person from another workspace is refused); the card only offers the team the board already lists.
  const assign = useMutation({
    mutationFn: ({ item, who }: { item: BoardItem; who: string }) => apiPatch(`/tasks/${item.id}`, { assignee: who }),
    onSuccess: () => toast(t('taskBoard.assignedMsg'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
    onSettled: refresh,
  })

  return (
    <>
      <PageHeader title={t('taskBoard.title')} />

      {data?.summary && <NowStrip summary={data.summary} onOverdue={() => { setPicked('overdue'); document.querySelector('[data-testid="lane-overdue"]')?.scrollIntoView?.({ block: 'start' }) }} />}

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
                    <button type="button" data-testid={`more-${lane}`} title={t('taskBoard.all')} aria-label={t('taskBoard.all')} onClick={() => setExpanded((e) => (e.includes(lane) ? e : [...e, lane]))} className="pressable inline-flex min-h-7 min-w-7 items-center justify-center text-[var(--color-ink-subtle)] hover:text-[var(--brand)]">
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
                    <TaskCard key={`${item.kind}-${item.id}`} item={item} team={data?.load ?? null} onAssign={(who) => assign.mutate({ item, who })} onDone={() => done.mutate(item)} onPostpone={(when, reason) => postpone.mutate({ item, when, reason })} />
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

function TaskCard({ item, team, onAssign, onDone, onPostpone }: { item: BoardItem; team: BoardLoad[] | null; onAssign: (who: string) => void; onDone: () => void; onPostpone: (when: PostponeKey, reason?: string) => void }) {
  const { t, i18n } = useTranslation()
  const [moving, setMoving] = useState(false)
  // A call put off is a decision with a reason; the time is picked first, then the reason, and the card moves on the second tap.
  const [pendingWhen, setPendingWhen] = useState<PostponeKey | null>(null)
  const [assigning, setAssigning] = useState(false)
  const late = item.bucket === 'overdue'
  const Kind = item.kind === 'follow_up' ? PhoneCall : CheckSquare
  const name = item.lead?.name ?? null
  const heading = item.title ?? name ?? '—'
  const hot = item.lead?.temperature === 'hot'
  const urgent = item.priority === 'urgent' || item.priority === 'high'
  const tone: Tone = late ? 'bad' : item.bucket === 'today' ? 'brand' : 'neutral'
  const what = [item.title && name ? name : null, item.note, urgent ? t(`tasks.priorities.${item.priority}`) : null].filter(Boolean).join(' · ')

  return (
    <li data-testid="board-card" data-kind={item.kind} className="h-full">
      <BoardCard
        title={heading}
        tone={tone}
        icon={Kind}
        figure={
          <span className="tabular inline-flex items-center gap-1 text-[0.8125rem] font-medium" title={item.due_at ? formatClock(item.due_at) : undefined}>
            <Clock className="size-3" aria-hidden />
            {item.due_at ? formatDue(item.due_at, i18n.language, late) : '—'}
          </span>
        }
        what={<span title={what || undefined} data-testid={urgent || hot ? 'board-flags' : undefined}>{what || t(`taskBoard.kind.${item.kind}`)}{hot && <Flame className="ms-1 inline size-3.5 text-[var(--color-danger)]" aria-label={t('taskBoard.hot')} />}</span>}
        decision={
          item.lead ? <Link to={`/leads/${item.lead.id}`} title={heading} className="inline-flex min-h-7 items-center font-semibold hover:underline">{t(`taskBoard.decision.${item.bucket}`)}</Link> : <span className="font-semibold">{t(`taskBoard.decision.${item.bucket}`)}</span>
        }
        foot={
          <>
            {item.lead?.phone && (
              <a href={`tel:${item.lead.phone}`} aria-label={t('leads.call')} title={t('leads.call')} className="pressable grid size-9 place-items-center rounded-full bg-[var(--brand-soft)] text-[var(--brand)]">
                <Phone className="size-4" aria-hidden />
              </a>
            )}
            {item.lead?.whatsapp && (
              <a href={whatsappLink(item.lead.whatsapp) ?? '#'} target="_blank" rel="noreferrer" aria-label={t('leads.whatsapp')} title={t('leads.whatsapp')} className="pressable grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-status-won)]">
                <MessageCircle className="size-4" aria-hidden />
              </a>
            )}
            {team && item.kind === 'task' && (
              <button type="button" aria-pressed={assigning} aria-label={t('taskBoard.assign')} title={item.assignee?.name ?? t('taskBoard.assign')} data-testid="board-assign" onClick={() => setAssigning((v) => !v)}
                className={cn('pressable ms-auto grid size-9 place-items-center rounded-full', assigning ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                <UserRoundPlus className="size-4" aria-hidden />
              </button>
            )}
            <button type="button" aria-pressed={moving} aria-label={t('taskBoard.postpone')} title={t('taskBoard.postpone')} data-testid="board-postpone" onClick={() => { setMoving((v) => !v); setPendingWhen(null) }}
              className={cn('pressable grid size-9 place-items-center rounded-full', !(team && item.kind === 'task') && 'ms-auto', moving ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
              <AlarmClock className="size-4" aria-hidden />
            </button>
            <button type="button" aria-label={t('taskBoard.done')} title={t('taskBoard.done')} data-testid="board-done" onClick={onDone}
              className="pressable grid size-9 place-items-center rounded-full bg-[var(--brand)] text-[var(--brand-contrast)]">
              <Check className="size-4" aria-hidden />
            </button>
            {assigning && team && (
              <OptionChips
                className="w-full"
                label={t('taskBoard.assign')}
                testId="board-assign-people"
                value={item.assignee?.id ?? ''}
                onChange={(who) => { setAssigning(false); if (who !== item.assignee?.id) onAssign(who) }}
                options={team.map((p) => ({ key: p.id, label: p.name }))}
              />
            )}
            {moving && !pendingWhen && (
              <OptionChips
                className="w-full"
                label={t('taskBoard.postpone')}
                testId="board-postpone-times"
                value=""
                onChange={(when) => {
                  if (item.kind === 'follow_up') { setPendingWhen(when as PostponeKey); return }
                  setMoving(false); onPostpone(when as PostponeKey)
                }}
                options={POSTPONE.map((p) => ({ key: p, label: t(`taskBoard.when.${p}`) }))}
              />
            )}
            {moving && pendingWhen && (
              <OptionChips
                className="w-full"
                label={t('myDay.snooze.why')}
                testId="board-postpone-reasons"
                value=""
                onChange={(reason) => { setMoving(false); setPendingWhen(null); onPostpone(pendingWhen, reason) }}
                options={SNOOZE_REASONS.map((r) => ({ key: r, label: t(`myDay.snooze.reasons.${r}`) }))}
              />
            )}
          </>
        }
      />
    </li>
  )
}

/**
 * What to know before the first card, from the server's count over everything this person may see: the longest wait,
 * how many of the waiting are hot customers, what was finished this week and how much of it on time. One press takes
 * the person to the late lane. A figure nobody could measure is a dash.
 */
function NowStrip({ summary, onOverdue }: { summary: BoardSummary; onOverdue: () => void }) {
  const { t, i18n } = useTranslation()
  const days = summary.oldest_overdue_hours === null ? null : Math.floor(summary.oldest_overdue_hours / 24)
  const age = summary.oldest_overdue_hours === null ? '—' : days && days > 0 ? t('taskBoard.now.days', { count: days }) : t('taskBoard.now.hours', { count: summary.oldest_overdue_hours })
  const press = (
    <button type="button" className="pressable inline-flex items-center rounded-full px-2.5 py-1 hover:underline" onClick={onOverdue} data-testid="now-open-late">{t('taskBoard.now.openLate')}</button>
  )

  return (
    <BoardGrid fill min="13rem" className="mb-3" testId="now-strip">
      <BoardCard testId="now-oldest" tone={summary.oldest_overdue_hours === null ? 'good' : 'bad'} icon={Hourglass} title={t('taskBoard.now.oldest')} figure={<span data-testid="now-oldest-value">{age}</span>}
        what={t('taskBoard.now.oldestWhat')} decision={summary.oldest_overdue_hours === null ? t('taskBoard.now.noneLate') : t('taskBoard.now.oldestDo')} foot={summary.oldest_overdue_hours === null ? undefined : press} />
      <BoardCard testId="now-hot" tone={summary.hot_overdue > 0 ? 'bad' : 'neutral'} icon={Flame} title={t('taskBoard.now.hot')} figure={<span data-testid="now-hot-value">{new Intl.NumberFormat(i18n.language).format(summary.hot_overdue)}</span>}
        what={t('taskBoard.now.hotWhat')} decision={summary.hot_overdue > 0 ? t('taskBoard.now.hotDo') : t('taskBoard.now.hotNone')} foot={summary.hot_overdue > 0 ? press : undefined} />
      <BoardCard testId="now-done" tone="brand" icon={Check} title={t('taskBoard.now.done')} figure={<span data-testid="now-done-value">{new Intl.NumberFormat(i18n.language).format(summary.done_7d)}</span>}
        what={t('taskBoard.now.doneWhat')} decision={t('taskBoard.now.doneDo')} />
      <BoardCard testId="now-ontime" tone={summary.on_time_pct === null ? 'neutral' : summary.on_time_pct >= 80 ? 'good' : 'warn'} icon={Target} title={t('taskBoard.now.onTime')} figure={<span data-testid="now-ontime-value" dir="ltr">{summary.on_time_pct === null ? '—' : `${summary.on_time_pct}%`}</span>}
        what={t('taskBoard.now.onTimeWhat')} decision={summary.on_time_pct === null ? t('taskBoard.now.onTimeNone') : summary.on_time_pct >= 80 ? t('taskBoard.now.onTimeGood') : t('taskBoard.now.onTimeDo')} />
    </BoardGrid>
  )
}
