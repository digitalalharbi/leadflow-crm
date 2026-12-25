import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Activity, ChevronDown, Clock, Layers, RotateCcw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ActionPill } from './ActionPill'
import { Button, Card, CardBody, EmptyState, ErrorState, MetricPill, Sheet, SkeletonCards } from '@/components/ui'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { FilterChips, Hint } from '@/components/boards'
import { apiGet, apiPost } from '@/lib/api'
import { cn } from '@/lib/cn'
import { formatLastSeen, formatNumber } from '@/lib/format'

interface FailedClass {
  job: string
  queue: string
  count_24h: number
  count_window: number
  last_failed_at: string | null
  reason: string | null
  hourly: number[]
  recent: Array<{ failed_at: string; reason: string }>
}

interface QueueRow {
  name: string
  waiting: number | null
  delayed: number | null
  reserved: number | null
  oldest_age_seconds: number | null
  oldest_job?: string | null
  oldest_attempts?: number | null
  failed_24h: number
}

export interface QueueBoardData {
  window_days: number
  connection: string
  worker_heartbeat_age_seconds: number | null
  totals: { failed_24h: number; failed_window: number; classes: number }
  classes: FailedClass[]
  queues: QueueRow[]
}

type Tone = 'danger' | 'warning' | 'success' | 'muted'

const TONE_BG: Record<Tone, string> = {
  danger: 'bg-[var(--color-danger)]',
  warning: 'bg-[var(--color-warning)]',
  success: 'bg-[var(--color-success)]',
  muted: 'bg-[var(--color-ink-subtle)]',
}

/** A class that failed in the last hour is on fire; in the last day, worth a look; older, history. */
export function classTone(c: Pick<FailedClass, 'count_24h' | 'last_failed_at'>, now = Date.now()): Tone {
  if (!c.last_failed_at) return 'muted'
  const age = now - new Date(c.last_failed_at).getTime()
  if (age <= 3_600_000) return 'danger'
  return c.count_24h > 0 ? 'warning' : 'muted'
}

/** A queue is fine when nothing old waits in it; a wait of minutes is a warning, of a quarter hour a fault. */
export function queueTone(q: QueueRow): Tone {
  if (q.oldest_age_seconds === null && q.waiting === null) return 'muted'
  if ((q.oldest_age_seconds ?? 0) >= 900) return 'danger'
  if ((q.oldest_age_seconds ?? 0) >= 120 || q.failed_24h > 0) return 'warning'
  return 'success'
}

/**
 * The platform's queues as one interactive board: how deep each queue is and how long its oldest job has waited, and
 * every job class that failed — a bar per hour, a mark for how fresh it is, a drill into why. Absent depth is a dash,
 * never a zero. Nothing a customer wrote is ever in it: the server sends class names, counts, times and a cleaned reason.
 */
export function QueueBoard() {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const [queue, setQueue] = useState('')
  const [onlyDay, setOnlyDay] = useState(false)
  const [open, setOpen] = useState<string | null>(null)
  const [retrying, setRetrying] = useState<FailedClass | null>(null)
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const retry = useMutation({
    mutationFn: (c: FailedClass) => apiPost<{ retried: number }>('/super-admin/queue-health/retry', { queue: c.queue, job: c.job, confirm: true }),
    onSuccess: (res) => {
      toast(t('queueBoard.retried', { count: res.retried }), 'success')
      setRetrying(null)
      void queryClient.invalidateQueries({ queryKey: ['platform-queue-health'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-queue-health'],
    queryFn: () => apiGet<QueueBoardData>('/super-admin/queue-health'),
    refetchInterval: 30_000,
  })

  if (isLoading) return <SkeletonCards count={4} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const age = (seconds: number | null) => {
    if (seconds === null) return '—'
    if (seconds < 60) return t('queueBoard.age.s', { n: seconds })
    if (seconds < 3600) return t('queueBoard.age.m', { n: Math.round(seconds / 60) })
    if (seconds < 86400) return t('queueBoard.age.h', { n: Math.round(seconds / 3600) })
    return t('queueBoard.age.d', { n: Math.round(seconds / 86400) })
  }

  const deepest = Math.max(1, ...data.queues.map((q) => q.waiting ?? 0))
  const classes = data.classes.filter((c) => (!queue || c.queue === queue) && (!onlyDay || c.count_24h > 0))
  const heartbeat = data.worker_heartbeat_age_seconds
  const heartbeatTone: Tone = heartbeat === null ? 'muted' : heartbeat <= 600 ? 'success' : 'danger'

  return (
    <div className="space-y-4" data-testid="queue-board">
      <div className="flex flex-wrap gap-2" data-testid="queue-pills">
        <ActionPill icon={Activity} tone={data.totals.failed_24h > 0 ? 'bad' : 'good'} label={t('queueBoard.failed24')} pressed={onlyDay} onPress={() => setOnlyDay(!onlyDay)} testId="queue-failed-24h" value={formatNumber(data.totals.failed_24h, lang)} />
        <ActionPill icon={Layers} label={t('queueBoard.classes')} pressed={!onlyDay && !queue} onPress={() => { setOnlyDay(false); setQueue('') }} testId="queue-classes" value={formatNumber(data.totals.classes, lang)} />
        <MetricPill icon={Clock} tone={heartbeatTone === 'success' ? 'good' : heartbeatTone === 'danger' ? 'bad' : 'neutral'} label={t('queueBoard.worker')} testId="queue-heartbeat" value={age(heartbeat)} />
        <Hint text={t('queueBoard.workerHint')} />
      </div>

      <div className="grid gap-3 [grid-template-columns:repeat(auto-fit,minmax(11rem,1fr))]" data-testid="queue-depths">
        {data.queues.map((q) => {
          const tone = queueTone(q)
          return (
            <Card key={q.name}>
              <CardBody className="space-y-2">
                <div className="flex items-center justify-between gap-2">
                  <p className="flex min-w-0 items-center gap-2 font-medium" title={q.name}>
                    <span aria-hidden className={cn('size-2.5 shrink-0 rounded-full', TONE_BG[tone])} data-testid={`queue-mark-${q.name}`} data-tone={tone} />
                    <span className="truncate">{q.name}</span>
                  </p>
                  <span className="t-caption tabular-nums" title={t('queueBoard.oldest')}>{age(q.oldest_age_seconds)}</span>
                </div>
                <div className="h-2 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
                  <div className={cn('h-full rounded-full', TONE_BG[tone])} style={{ width: `${q.waiting === null ? 0 : Math.max(q.waiting > 0 ? 4 : 0, Math.round((q.waiting / deepest) * 100))}%` }} />
                </div>
                {q.oldest_job && (q.oldest_age_seconds ?? 0) >= 120 && (
                  <p className="t-caption truncate" title={q.oldest_job} data-testid={`queue-oldest-${q.name}`}>
                    {q.oldest_job} · {t('queueBoard.attempts', { count: q.oldest_attempts ?? 0 })}{q.delayed ? ` · ${t('queueBoard.delayedShort')} ${formatNumber(q.delayed, lang)}` : ''}
                  </p>
                )}
                <p className="t-caption flex justify-between tabular-nums">
                  <span data-testid={`queue-waiting-${q.name}`}>{t('queueBoard.waiting')} {q.waiting === null ? '—' : formatNumber(q.waiting, lang)}</span>
                  <span>{t('queueBoard.failedShort')} {formatNumber(q.failed_24h, lang)}</span>
                </p>
              </CardBody>
            </Card>
          )
        })}
      </div>

      {data.queues.length > 1 && (
        <FilterChips
          label={t('queueBoard.queue')}
          allLabel={t('queueBoard.all')}
          options={data.queues.map((q) => ({ key: q.name, label: q.name }))}
          value={queue}
          onChange={setQueue}
          testId="queue-filter"
        />
      )}

      {classes.length === 0 ? (
        <EmptyState title={t('queueBoard.noneTitle')} body={t('queueBoard.noneBody', { days: data.window_days })} />
      ) : (
        <ul className="space-y-2" data-testid="queue-classes-list">
          {classes.map((c) => {
            const key = `${c.queue}|${c.job}`
            const expanded = open === key
            const tone = classTone(c)
            const tallest = Math.max(1, ...c.hourly)
            return (
              <li key={key}>
                <Card>
                  <button
                    type="button"
                    aria-expanded={expanded}
                    onClick={() => setOpen(expanded ? null : key)}
                    className="pressable flex w-full min-w-0 items-center gap-3 p-3 text-start"
                    data-testid={`queue-class-${c.job}`}
                  >
                    <span aria-hidden className={cn('size-2.5 shrink-0 rounded-full', TONE_BG[tone])} data-tone={tone} />
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-medium" title={c.job}>{c.job}</span>
                      <span className="t-caption block truncate" title={c.queue}>{c.queue} · {formatLastSeen(c.last_failed_at, lang)}</span>
                    </span>
                    <span className="flex h-8 shrink-0 items-end gap-px" aria-hidden>
                      {c.hourly.map((n, i) => (
                        <span key={i} className={cn('w-1 rounded-sm', n > 0 ? TONE_BG[tone] : 'bg-[var(--color-chrome-fill)]')} style={{ height: `${n > 0 ? Math.max(15, Math.round((n / tallest) * 100)) : 12}%` }} />
                      ))}
                    </span>
                    <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.875rem] font-semibold tabular-nums" title={t('queueBoard.windowCount', { count: c.count_window, days: data.window_days })}>
                      {formatNumber(c.count_24h, lang)}
                    </span>
                    <ChevronDown className={cn('size-4 shrink-0 transition-transform', expanded && 'rotate-180')} aria-hidden />
                  </button>
                  {expanded && (
                    <CardBody className="space-y-2 border-t border-[var(--color-line)]" data-testid={`queue-drill-${c.job}`}>
                      <Button size="sm" variant="secondary" icon={<RotateCcw className="size-4" />} onClick={() => setRetrying(c)} data-testid={`queue-retry-${c.job}`}>
                        {t('queueBoard.retry')}
                      </Button>
                      {c.recent.map((r, i) => (
                        <div key={i} className="rounded-xl bg-[var(--color-surface-muted)] px-3 py-2">
                          <p className="t-caption tabular-nums">{formatLastSeen(r.failed_at, lang)}</p>
                          <p className="break-words text-[0.9375rem]" dir="ltr">{r.reason || '—'}</p>
                        </div>
                      ))}
                    </CardBody>
                  )}
                </Card>
              </li>
            )
          })}
        </ul>
      )}
      <Sheet
        open={retrying !== null}
        onClose={() => setRetrying(null)}
        title={t('queueBoard.retryTitle')}
        steps={[{ key: 'confirm', title: retrying?.job ?? '', body: <p className="text-[0.9375rem]" data-testid="queue-retry-confirm">{t('queueBoard.retryBody', { queue: retrying?.queue ?? '' })}</p> }]}
        doneLabel={t('queueBoard.retryDone')}
        busy={retry.isPending}
        onDone={() => retrying && retry.mutate(retrying)}
        testId="queue-retry-sheet"
      />
    </div>
  )
}
