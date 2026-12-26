import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, History, Play, RotateCw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { canResume, CATCHUP_SPANS, catchupsQuery, resumeCatchup, sinceDate, startCatchup, type Catchup } from '@/features/catchups'
import { formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const STATUS_TONE: Record<Catchup['status'], string> = {
  queued: 'var(--color-info)',
  running: 'var(--color-info)',
  done: 'var(--color-success)',
  failed: 'var(--color-danger)',
  stalled: 'var(--color-warning)',
  unreconciled: 'var(--color-warning)',
}

/**
 * Bring what a source has had since a chosen day, through the same read the live sync uses. Choose how far back as chips,
 * start, watch the place it reached and the source's people before and after; a stopped one resumes from where it was.
 */
export function CatchUpPanel({ integrationId, provider }: { integrationId: string; provider: string }) {
  const { t, i18n } = useTranslation()
  const client = useQueryClient()
  const [open, setOpen] = useState(false)
  const [span, setSpan] = useState<string>('30')
  const { data, isError, refetch } = useQuery({ ...catchupsQuery(integrationId), enabled: open })

  const refresh = () => client.invalidateQueries({ queryKey: ['integration-catchups', integrationId] })
  const start = useMutation({ mutationFn: () => startCatchup(integrationId, sinceDate(Number(span))), onSuccess: refresh })
  const resume = useMutation({ mutationFn: (id: string) => resumeCatchup(integrationId, id), onSuccess: refresh })
  const latest = data?.catchups[0]
  const busy = latest?.status === 'queued' || latest?.status === 'running'

  return (
    <div className="space-y-2" data-testid={`catchup-${provider}`}>
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        title={t('health.board.catchup.hint')}
        className="pressable t-small flex w-full items-center gap-1.5 rounded-lg px-1 py-1 text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]"
        data-testid={`catchup-toggle-${provider}`}
      >
        <History className="size-3.5 shrink-0" aria-hidden />
        <span className="truncate">{t('health.board.catchup.title')}</span>
      </button>

      {open && isError && (
        <p className="t-small text-[var(--color-danger)]" role="alert">
          {t('health.board.catchup.loadFailed')}{' '}
          <button type="button" className="underline" onClick={() => refetch()}>{t('common.retry')}</button>
        </p>
      )}

      {open && data && !data.supported && (
        <p className="t-small flex items-center gap-1.5 text-[var(--color-ink-subtle)]" data-testid="catchup-unsupported" title={t('health.board.catchup.unsupportedWhy')}>
          <AlertTriangle className="size-3.5 shrink-0" aria-hidden />
          {t('health.board.catchup.unsupported')}
        </p>
      )}

      {open && data?.supported && (
        <div className="space-y-2.5">
          <div className="flex flex-wrap items-center gap-2">
            <OptionChips
              label={t('health.board.catchup.since')}
              options={CATCHUP_SPANS.map((d) => ({ key: String(d), label: t('health.board.catchup.days', { n: d }) }))}
              value={span}
              onChange={(key) => key && setSpan(key)}
              testId={`catchup-span-${provider}`}
            />
            <Button size="sm" icon={<Play className="size-4" />} loading={start.isPending} disabled={busy} onClick={() => start.mutate()} data-testid={`catchup-start-${provider}`}>
              {t('health.board.catchup.start')}
            </Button>
          </div>
          {start.isError && <p className="t-small text-[var(--color-danger)]" role="alert" data-testid="catchup-start-error">{t('health.board.catchup.startFailed')}</p>}

          {latest ? (
            <CatchupProgress
              catchup={latest}
              lang={i18n.language}
              resuming={resume.isPending}
              onResume={() => resume.mutate(latest.id)}
            />
          ) : (
            <p className="t-small text-[var(--color-ink-subtle)]" data-testid="catchup-empty">{t('health.board.catchup.none')}</p>
          )}
        </div>
      )}
    </div>
  )
}

function CatchupProgress({ catchup: c, lang, resuming, onResume }: { catchup: Catchup; lang: string; resuming: boolean; onResume: () => void }) {
  const { t } = useTranslation()
  const tone = STATUS_TONE[c.status]
  const pct = c.status === 'done' ? 100 : c.progress
  const reason = c.error ? t(`health.board.catchup.why.${c.error}`, { defaultValue: c.error }) : null

  return (
    <div className="space-y-2 rounded-xl border border-[var(--color-line)] p-2.5" data-testid="catchup-progress" data-status={c.status}>
      <div className="flex items-center justify-between gap-2">
        <span className="t-small flex min-w-0 items-center gap-1.5 font-medium" style={{ color: tone }} title={reason ?? undefined}>
          <span className="inline-block size-2 shrink-0 rounded-full" style={{ background: tone }} aria-hidden />
          <span className="truncate">{t(`health.board.catchup.status.${c.status}`)}</span>
        </span>
        <span className="t-small shrink-0 text-[var(--color-ink-subtle)]" title={t('health.board.catchup.sinceDate')}>{c.since ?? '—'}</span>
      </div>

      <div className="h-2 w-full overflow-hidden rounded-full bg-[var(--color-line)]" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct ?? undefined} data-testid="catchup-bar">
        {pct !== null && <span className={cn('block h-full rounded-full transition-[width]')} style={{ width: `${pct}%`, background: tone }} />}
      </div>

      <dl className="grid grid-cols-4 gap-1 text-center" data-testid="catchup-stats">
        {(['fetched', 'created', 'skipped', 'failed'] as const).map((key) => (
          <div key={key} className="min-w-0">
            <dt className="t-small truncate text-[var(--color-ink-subtle)]" title={t(`health.board.catchup.kind.${key}`)}>{t(`health.board.catchup.kind.${key}`)}</dt>
            <dd className="font-semibold tabular-nums">{c.attempts > 0 ? formatNumber(c[key]) : '—'}</dd>
          </div>
        ))}
      </dl>

      <div className="t-small flex items-center justify-between gap-2 text-[var(--color-ink-muted)]" data-testid="catchup-people" title={t('health.board.catchup.peopleHint')}>
        <span className="tabular-nums">
          {c.before ? formatNumber(c.before.leads) : '—'} <span aria-hidden>→</span> {c.after ? formatNumber(c.after.leads) : '—'}
        </span>
        {c.new_leads !== null && <span className="font-semibold tabular-nums" style={{ color: c.new_leads > 0 ? 'var(--color-success)' : undefined }}>+{formatNumber(c.new_leads)}</span>}
        {c.checkpoint_at && <span className="truncate" title={t('health.board.catchup.checkpoint')}>{formatLastSeen(c.checkpoint_at, lang)}</span>}
      </div>

      {reason && (
        <p className="t-small flex items-center gap-1.5 text-[var(--color-warning)]" data-testid="catchup-reason">
          <AlertTriangle className="size-3.5 shrink-0" aria-hidden />
          <span className="truncate" title={reason}>{reason}</span>
        </p>
      )}

      {canResume(c) && (
        <Button variant="outline" size="sm" className="w-full" icon={<RotateCw className="size-4" />} loading={resuming} onClick={onResume} data-testid="catchup-resume">
          {t('health.board.catchup.resume')}
        </Button>
      )}
    </div>
  )
}
