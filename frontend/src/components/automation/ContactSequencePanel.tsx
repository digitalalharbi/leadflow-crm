import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { RotateCcw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, PendingBlock } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { fetchSequence, fetchSequenceRuns, retrySequenceRun, saveSequence, type SequenceStatus } from '@/features/automation'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'

/** Minutes between tries, after the first. The server keeps whatever the workspace saved; these are the quick choices. */
const PACES: Record<string, number[]> = {
  gentle: [1440, 2880, 4320],
  standard: [180, 1440, 2880, 4320],
  intensive: [60, 180, 720, 1440],
}

const STATUSES: SequenceStatus[] = ['active', 'completed', 'stopped', 'exhausted', 'failed']

const paceOf = (gaps: number[]) => Object.keys(PACES).find((key) => PACES[key].join() === gaps.join()) ?? 'custom'

/**
 * The follow-up sequence in a few chips: pace, attempts, working hours, on or off. Below it, what is running and
 * what was stopped and why, with a safe "try again" on a run that got stuck.
 */
export function ContactSequencePanel() {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()

  const sequence = useQuery({ queryKey: ['contact-sequence'], queryFn: fetchSequence })
  const runs = useQuery({ queryKey: ['contact-sequence-runs'], queryFn: () => fetchSequenceRuns() })

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['contact-sequence'] })
    void queryClient.invalidateQueries({ queryKey: ['contact-sequence-runs'] })
  }

  const save = useMutation({
    mutationFn: saveSequence,
    onSuccess: () => { refresh(); toast(t('automation.sequence.saved'), 'success') },
    onError: (error) => toast(translateError(error), 'error'),
  })
  const retry = useMutation({
    mutationFn: retrySequenceRun,
    onSuccess: () => { refresh(); toast(t('automation.sequence.retried'), 'success') },
    onError: (error) => toast(translateError(error), 'error'),
  })

  if (!sequence.data) return <PendingBlock className="h-48" failed={sequence.isError} onRetry={() => void sequence.refetch()} />

  const { sequence: s, stats } = sequence.data
  const pace = paceOf(s.gaps)
  const yesNo = [{ key: 'yes', label: t('automation.sequence.yes') }, { key: 'no', label: t('automation.sequence.no') }]

  return (
    <div className="space-y-4" data-testid="sequence-panel">
      <Card>
        <CardBody className="space-y-3">
          <div>
            <h3 className="text-[1.0625rem] font-bold">{t('automation.sequence.title')}</h3>
            <p className="t-caption">{t('automation.sequence.hint')}</p>
          </div>
          <OptionChips label={t('automation.sequence.title')} testId="sequence-enabled" value={s.is_enabled ? 'on' : 'off'}
            onChange={(key) => save.mutate({ is_enabled: key === 'on' })}
            options={[{ key: 'on', label: t('automation.sequence.on') }, { key: 'off', label: t('automation.sequence.off') }]} />
          <OptionChips label={t('automation.sequence.pace')} testId="sequence-pace" value={pace}
            onChange={(key) => { if (PACES[key]) save.mutate({ gaps: PACES[key] }) }}
            options={[...Object.keys(PACES), ...(pace === 'custom' ? ['custom'] : [])].map((key) => ({ key, label: t(`automation.sequence.${key}`) }))} />
          <OptionChips label={t('automation.sequence.attempts')} testId="sequence-attempts" value={String(s.max_attempts)}
            onChange={(key) => save.mutate({ max_attempts: Number(key) })}
            options={[...new Set([3, 5, 7, s.max_attempts])].toSorted((a, b) => a - b).map((n) => ({ key: String(n), label: String(n) }))} />
          <OptionChips label={t('automation.sequence.hours')} testId="sequence-hours" value={s.working_hours_only ? 'yes' : 'no'}
            onChange={(key) => save.mutate({ working_hours_only: key === 'yes' })} options={yesNo} />
        </CardBody>
      </Card>

      <div className="flex flex-wrap gap-2" data-testid="sequence-stats">
        {STATUSES.map((status) => (
          <span key={status} className="rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-medium">
            {t(`automation.sequence.${status}`)} <b className="tabular-nums">{stats[status] ?? 0}</b>
          </span>
        ))}
      </div>

      <section className="space-y-2">
        <h3 className="text-[1.0625rem] font-bold">{t('automation.sequence.runs')}</h3>
        {!runs.data ? <PendingBlock className="h-24" failed={runs.isError} onRetry={() => void runs.refetch()} />
          : runs.data.runs.length === 0 ? <p className="t-caption" data-testid="sequence-empty">{t('automation.sequence.empty')}</p>
            : runs.data.runs.map((run) => (
              <Card key={run.id}>
                <CardBody className="flex flex-wrap items-center gap-2" data-testid="sequence-run">
                  <span className="min-w-0 flex-1 truncate font-semibold">{run.lead.name ?? '—'}</span>
                  <span className={cn('rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', run.status === 'failed' ? 'bg-[color-mix(in_srgb,var(--color-danger,#c62828)_14%,transparent)]' : 'bg-[var(--color-chrome-fill)]')}>
                    {t(`automation.sequence.${run.status}`)}
                  </span>
                  <span className="t-caption tabular-nums">{t('automation.sequence.attemptsOf', { n: run.attempts, max: s.max_attempts })}</span>
                  {run.stop_reason && <span className="t-caption">{t(`automation.sequence.reason.${run.stop_reason}`, { defaultValue: run.stop_reason })}</span>}
                  {run.status === 'active' && run.next_due_at && <span className="t-caption">{t('automation.sequence.next')} {formatRelative(run.next_due_at)}</span>}
                  {run.status === 'failed' && (
                    <button type="button" title={t('automation.sequence.retry')} aria-label={t('automation.sequence.retry')} disabled={retry.isPending}
                      onClick={() => retry.mutate(run.id)} className="pressable grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)]" data-testid="sequence-retry">
                      <RotateCcw className="size-4" aria-hidden />
                    </button>
                  )}
                </CardBody>
              </Card>
            ))}
      </section>
    </div>
  )
}
