import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, CalendarCheck, Check, MessageCircle, Phone } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui/CompactRow'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { apiGetPaginated, apiPatch, apiPost } from '@/lib/api'
import { postponeTo, type PostponeKey } from '@/features/taskBoard'
import { SNOOZE_REASONS } from '@/features/myDay'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { formatClock, formatDateTime, formatDue, whatsappLink } from '@/lib/format'
import {
  Button, Card, EmptyState, ErrorState, Input, PageHeader, Pagination,
  SkeletonTable, Textarea, Modal, TemperatureBadge,
} from '@/components/ui'
import type { FollowUp, FollowUpOutcome, PaginationMeta } from '@/types/api'
import { completeTask, fetchTasks } from '@/features/tasks'
import { cn } from '@/lib/cn'

type Bucket = 'overdue' | 'today' | 'upcoming' | 'missed' | 'completed'

/*
 * "Missed" sits between the work still waiting and the work that got done: it
 * is the work that will never happen now, which is the number a manager asking
 * "how much are we dropping" actually wants.
 */
const BUCKETS: Bucket[] = ['overdue', 'today', 'upcoming', 'missed', 'completed']

const OUTCOMES: FollowUpOutcome[] = [
  'replied', 'no_answer', 'interested', 'not_interested', 'callback', 'appointment',
]

/** Days from now, or a date the rep picks. */
type NextIn = '' | '1' | '3' | '7' | 'custom'


export function FollowUpsPage() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [searchParams, setSearchParams] = useSearchParams()
  const [page, setPage] = useState(1)

  const requested = searchParams.get('bucket')
  const bucket: Bucket = BUCKETS.includes(requested as Bucket) ? (requested as Bucket) : 'today'

  function selectBucket(next: Bucket) {
    setSearchParams({ bucket: next }, { replace: true })
    setPage(1)
  }
  const [completing, setCompleting] = useState<FollowUp | null>(null)
  const [outcome, setOutcome] = useState('')
  const [result, setResult] = useState<FollowUpOutcome | ''>('')
  const [nextIn, setNextIn] = useState<NextIn>('')
  const [customDate, setCustomDate] = useState('')

  /** The next follow-up as an ISO instant, or nothing if none was chosen. */
  const nextDueAt = () => {
    if (nextIn === '') return null
    if (nextIn === 'custom') return customDate ? new Date(customDate).toISOString() : null

    const date = new Date()
    date.setDate(date.getDate() + Number(nextIn))
    // Mid-morning: a follow-up due at the exact minute it was created is a
    // reminder nobody can act on.
    date.setHours(10, 0, 0, 0)

    return date.toISOString()
  }

  const { data: counts } = useQuery({
    queryKey: ['follow-up-counts'],
    queryFn: () => apiGetPaginated<{ overdue: number; today: number; upcoming: number }>('/follow-ups/counts').then((r) => r.data),
  })

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['follow-ups', bucket, page],
    queryFn: () =>
      apiGetPaginated<FollowUp[]>('/follow-ups', { bucket, page, per_page: 25 }) as Promise<{
        data: FollowUp[]
        meta: PaginationMeta | undefined
      }>,
    placeholderData: (previous) => previous,
  })

  const completeMutation = useMutation({
    mutationFn: (followUp: FollowUp) =>
      apiPost(`/follow-ups/${followUp.id}/complete`, {
        outcome: result || undefined,
        outcome_note: outcome || undefined,
        next_due_at: nextDueAt() || undefined,
      }),
    onSuccess: () => {
      toast(t('followUps.completedMsg'), 'success')
      setCompleting(null)
      setOutcome('')
      setResult('')
      setNextIn('')
      setCustomDate('')
      void queryClient.invalidateQueries({ queryKey: ['lead'] })
      void queryClient.invalidateQueries({ queryKey: ['follow-ups'] })
      void queryClient.invalidateQueries({ queryKey: ['follow-up-counts'] })
      void queryClient.invalidateQueries({ queryKey: ['dashboard'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // A call put off is a decision with a reason: the time first, then why, and the move is sent on the second tap.
  const [postponing, setPostponing] = useState<string | null>(null)
  const [postponeWhen, setPostponeWhen] = useState<PostponeKey | null>(null)
  const postponeMutation = useMutation({
    mutationFn: ({ id, when, reason }: { id: string; when: PostponeKey; reason: string }) => apiPatch(`/follow-ups/${id}`, { due_at: postponeTo(when), reason }),
    onSuccess: () => {
      toast(t('taskBoard.movedMsg'), 'success')
      setPostponing(null)
      setPostponeWhen(null)
      void queryClient.invalidateQueries({ queryKey: ['follow-ups'] })
      void queryClient.invalidateQueries({ queryKey: ['follow-up-counts'] })
      void queryClient.invalidateQueries({ queryKey: ['lead'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // The late backlog (a workspace can hold over a thousand) is cleared a page at a time: one time, one reason, the whole page.
  const [bulk, setBulk] = useState<'closed' | 'time' | PostponeKey>('closed')
  const bulkMutation = useMutation({
    mutationFn: ({ ids, when, reason }: { ids: string[]; when: PostponeKey; reason: string }) =>
      apiPost<{ moved: number; skipped: number }>('/follow-ups/bulk-postpone', { ids, due_at: postponeTo(when), reason }),
    onSuccess: (result) => {
      toast(t('followUps.bulkDone', { count: result?.moved ?? 0 }), 'success')
      setBulk('closed')
      void queryClient.invalidateQueries({ queryKey: ['follow-ups'] })
      void queryClient.invalidateQueries({ queryKey: ['follow-up-counts'] })
      void queryClient.invalidateQueries({ queryKey: ['lead'] })
      void queryClient.invalidateQueries({ queryKey: ['my-day'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const followUps = data?.data ?? []

  const emptyText: Record<Bucket, string> = {
    overdue: t('followUps.emptyOverdue'),
    today: t('followUps.emptyToday'),
    upcoming: t('followUps.emptyUpcoming'),
    missed: t('followUps.emptyMissed'),
    completed: t('followUps.emptyCompleted'),
  }

  const badge = (key: Bucket) =>
    key === 'overdue' ? counts?.overdue : key === 'today' ? counts?.today : key === 'upcoming' ? counts?.upcoming : undefined

  return (
    <>
      <PageHeader title={t('followUps.title')} subtitle={t('followUps.subtitle')} />

      <DueTasks />

      <Card className="overflow-hidden">
        {/* Buckets as one board: the late ones are coloured and their number is the list they open. */}
        <div className="flex flex-wrap gap-2 border-b border-[var(--color-line)] p-2.5" data-testid="follow-up-buckets">
          {BUCKETS.map((key) => {
            const count = badge(key)
            const late = key === 'overdue' && (count ?? 0) > 0
            const on = bucket === key

            return (
              <button
                key={key}
                type="button"
                aria-pressed={on}
                data-testid={`follow-up-bucket-${key}`}
                onClick={() => selectBucket(key)}
                className={cn(
                  'pressable flex min-h-11 min-w-0 flex-[1_1_7rem] items-center justify-between gap-2 rounded-[var(--radius-card)] border px-3 py-2 text-start transition-colors',
                  on
                    ? 'border-transparent bg-[var(--brand)] text-[var(--brand-ink)] shadow-[var(--shadow-card)]'
                    : late
                      ? 'border-[var(--color-danger)] bg-[color-mix(in_srgb,var(--color-danger)_8%,transparent)]'
                      : 'border-[var(--color-line)] bg-[var(--color-surface)] hover:bg-[var(--color-surface-muted)]',
                )}
              >
                <span className="min-w-0 truncate text-[0.9375rem] font-medium" title={t(`followUps.${key}`)}>{t(`followUps.${key}`)}</span>
                <span className={cn('tabular text-[1.25rem] font-extrabold leading-none', late && !on && 'text-[var(--color-danger)]')} dir="ltr">
                  {count === undefined ? '' : count}
                </span>
              </button>
            )
          })}
        </div>

        {bucket === 'overdue' && followUps.length > 0 && (
          <div className="flex flex-wrap items-center gap-2 border-b border-[var(--color-line)] px-3 py-2" data-testid="bulk-bar">
            <button
              type="button"
              aria-pressed={bulk !== 'closed'}
              data-testid="bulk-open"
              onClick={() => setBulk((v) => (v === 'closed' ? 'time' : 'closed'))}
              className="pressable inline-flex min-h-9 items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-3 text-[0.9375rem] font-medium"
            >
              <AlarmClock className="size-4" aria-hidden />
              {t('followUps.bulkPage', { count: followUps.length })}
            </button>
            {bulk === 'time' && (
              <OptionChips
                label={t('taskBoard.postpone')}
                testId="bulk-times"
                value=""
                onChange={(when) => setBulk(when as PostponeKey)}
                options={(['hour', 'tomorrow', 'three', 'week'] as const).map((k) => ({ key: k, label: t(`taskBoard.when.${k}`) }))}
              />
            )}
            {bulk !== 'closed' && bulk !== 'time' && (
              <OptionChips
                label={t('myDay.snooze.why')}
                testId="bulk-reasons"
                value=""
                onChange={(reason) => bulkMutation.mutate({ ids: followUps.map((f) => f.id), when: bulk, reason })}
                options={SNOOZE_REASONS.map((r) => ({ key: r, label: t(`myDay.snooze.reasons.${r}`) }))}
              />
            )}
          </div>
        )}

        {isError ? (
          <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
        ) : isLoading ? (
          <SkeletonTable rows={6} cols={4} />
        ) : followUps.length === 0 ? (
          <EmptyState icon={<CalendarCheck className="size-6" />} title={emptyText[bucket]} />
        ) : (
          <>
            <CompactList testId="follow-up-list">
              {followUps.map((followUp) => {
                const lead = followUp.lead
                const late = followUp.is_overdue
                const subtitle = [followUp.assignee?.name, followUp.outcome ? t(`outcomes.${followUp.outcome}`) : null, followUp.outcome_note ?? followUp.note].filter(Boolean).join(' · ')
                const tool = 'pressable grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]'

                return (
                  <li key={followUp.id} data-testid="follow-up-row" className="min-w-0 border-b border-[var(--color-border)] last:border-b-0">
                    <ul className="min-w-0 [&>li]:border-b-0">
                      <CompactRow
                        title={lead?.full_name || '—'}
                        subtitle={subtitle || null}
                        tone={late ? 'bad' : 'neutral'}
                        icon={AlarmClock}
                        mark={late ? t('followUps.overdue') : t('followUps.title')}
                        href={lead ? `/leads/${lead.id}` : undefined}
                        figure={<span title={formatDateTime(followUp.due_at, i18n.language)} className={cn('whitespace-nowrap text-[0.8125rem] font-medium', late && 'text-[var(--color-danger)]')}>{formatDue(followUp.due_at, i18n.language, late)} · <span dir="ltr">{formatClock(followUp.due_at)}</span></span>}
                        action={
                          <span className="flex items-center gap-1">
                            {lead?.temperature && <TemperatureBadge temperature={lead.temperature} />}
                            {lead?.phone && (
                              <a href={`tel:${lead.phone}`} aria-label={t('leads.call')} title={t('leads.call')} className={cn(tool, 'hover:text-[var(--brand)]')}><Phone className="size-4" aria-hidden /></a>
                            )}
                            {lead?.whatsapp && (
                              <a href={whatsappLink(lead.whatsapp) ?? '#'} target="_blank" rel="noreferrer" aria-label={t('leads.whatsapp')} title={t('leads.whatsapp')} className={cn(tool, 'hover:text-[var(--color-status-won)]')}><MessageCircle className="size-4" aria-hidden /></a>
                            )}
                            {followUp.status === 'pending' && (
                              <button type="button" aria-pressed={postponing === followUp.id} aria-label={t('taskBoard.postpone')} title={t('taskBoard.postpone')} data-testid="postpone-follow-up"
                                onClick={() => { setPostponing((cur) => (cur === followUp.id ? null : followUp.id)); setPostponeWhen(null) }}
                                className={cn(tool, postponing === followUp.id && 'bg-[var(--brand-soft)] text-[var(--brand)]')}><AlarmClock className="size-4" aria-hidden /></button>
                            )}
                            {followUp.status === 'pending' && (
                              <button type="button" aria-label={t('followUps.complete')} title={t('followUps.complete')} data-testid="complete-follow-up" onClick={() => setCompleting(followUp)}
                                className="pressable grid size-9 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-[var(--brand-contrast)]"><Check className="size-4" aria-hidden /></button>
                            )}
                          </span>
                        }
                      />
                    </ul>
                    {postponing === followUp.id && !postponeWhen && (
                      <OptionChips className="w-full px-[var(--row-px)] pb-1" label={t('taskBoard.postpone')} testId="postpone-times" value="" onChange={(when) => setPostponeWhen(when as PostponeKey)}
                        options={(['hour', 'tomorrow', 'three', 'week'] as const).map((k) => ({ key: k, label: t(`taskBoard.when.${k}`) }))} />
                    )}
                    {postponing === followUp.id && postponeWhen && (
                      <OptionChips className="w-full px-[var(--row-px)] pb-1" label={t('myDay.snooze.why')} testId="postpone-reasons" value="" onChange={(reason) => postponeMutation.mutate({ id: followUp.id, when: postponeWhen, reason })}
                        options={SNOOZE_REASONS.map((r) => ({ key: r, label: t(`myDay.snooze.reasons.${r}`) }))} />
                    )}
                  </li>
                )
              })}
            </CompactList>

            <Pagination meta={data?.meta} onPageChange={setPage} />
          </>
        )}
      </Card>

      <Modal
        open={Boolean(completing)}
        onClose={() => setCompleting(null)}
        title={t('followUps.complete')}
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setCompleting(null)}>{t('common.cancel')}</Button>
            <Button
              loading={completeMutation.isPending}
              onClick={() => completing && completeMutation.mutate(completing)}
            >
              {t('common.confirm')}
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          <p className="text-[1rem] font-medium">{completing?.lead?.full_name}</p>

          {/*
            What happened is a choice, not a sentence: a free-text box cannot be
            counted, and "what did the call produce?" is the question the
            reports need answered.
          */}
          <FilterChips
            label={t('outcomes.label')}
            allLabel={t('common.none')}
            testId="followup-outcome"
            value={result}
            onChange={(v) => setResult(v as FollowUpOutcome | '')}
            options={OUTCOMES.map((o) => ({ key: o, label: t(`outcomes.${o}`) }))}
          />

          {/* "Call them again in three days" is the most common next step, so
              it is one click rather than a date picker. */}
          <FilterChips
            label={t('outcomes.nextFollowUp')}
            allLabel={t('outcomes.noNext')}
            testId="followup-next"
            value={nextIn}
            onChange={(v) => setNextIn(v as NextIn)}
            options={[
              { key: '1', label: t('outcomes.tomorrow') },
              { key: '3', label: t('outcomes.inThreeDays') },
              { key: '7', label: t('outcomes.inAWeek') },
              { key: 'custom', label: t('outcomes.customDate') },
            ]}
          />

          {nextIn === 'custom' && (
            <Input
              type="datetime-local"
              label={t('outcomes.customDate')}
              value={customDate}
              data-testid="followup-next-date"
              onChange={(e) => setCustomDate(e.target.value)}
            />
          )}

          <Textarea
            label={t('followUps.outcomeNote')}
            hint={t('common.optional')}
            value={outcome}
            data-testid="followup-note"
            onChange={(e) => setOutcome(e.target.value)}
          />
        </div>
      </Modal>
    </>
  )
}

/** Work with a due time that is not a call back: what is late or due today, wherever it was written. */
function DueTasks() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data: overdue } = useQuery({ queryKey: ['tasks', 'due', 'overdue'], queryFn: () => fetchTasks({ bucket: 'overdue', mine: true }) })
  const { data: today } = useQuery({ queryKey: ['tasks', 'due', 'today'], queryFn: () => fetchTasks({ bucket: 'today', mine: true }) })
  const done = useMutation({
    mutationFn: completeTask,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['tasks'] }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const seen = new Set<string>()
  const rows = [...(overdue ?? []), ...(today ?? [])].filter((task) => !seen.has(task.id) && seen.add(task.id))

  if (rows.length === 0) return null

  return (
    <Card className="mb-4 p-4" data-testid="due-tasks">
      <h2 className="t-section-title mb-2">{t('tasks.dueNow')}</h2>
      <ul className="divide-y divide-[var(--color-line)]">
        {rows.map((task) => (
          <li key={task.id} className="flex flex-wrap items-center justify-between gap-2 py-2" data-testid="due-task">
            <div className="min-w-0 max-w-full flex-1 basis-40">
              <p className="truncate font-medium" title={task.title}>{task.lead ? <Link to={`/leads/${task.lead.id}`} className="block truncate hover:underline">{task.title}</Link> : task.title}</p>
              <p className="t-caption">{[task.lead?.name, task.due_at ? formatDateTime(task.due_at, i18n.language) : null].filter(Boolean).join(' · ')}</p>
            </div>
            <Button size="sm" variant="ghost" loading={done.isPending && done.variables === task.id} onClick={() => done.mutate(task.id)} data-testid="due-task-done">{t('tasks.done')}</Button>
          </li>
        ))}
      </ul>
    </Card>
  )
}
