import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Check, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { bulkDecideQualification, decideQualification, NOT_QUALIFIED_REASONS, type QualifyDecision } from '@/features/qualification'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import type { QualificationStatus } from '@/types/api'

/**
 * One tap to say a lead is qualified; two to say it is not (the second is the reason, which is never
 * optional). The same control on the lead card, the list's bulk bar and the inbox: it takes the leads'
 * ids and decides for one or many, so the three places cannot drift apart.
 */
export function QualifyChips({ ids, status, onDone, className, testId = 'qualify' }: {
  ids: string[]
  status?: QualificationStatus
  onDone?: () => void
  className?: string
  testId?: string
}) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [choosing, setChoosing] = useState(false)

  const send = useMutation({
    mutationFn: (decision: QualifyDecision) => (ids.length === 1 ? decideQualification(ids[0], decision).then(() => ({ updated: 1, skipped: 0 })) : bulkDecideQualification(ids, decision)),
    onSuccess: (result) => {
      setChoosing(false)
      for (const key of ['lead', 'leads', 'lead-segments', 'qualification-board', 'inbox', 'lead-score']) void queryClient.invalidateQueries({ queryKey: [key] })
      toast(result.skipped > 0 ? t('qualify.doneSome', { n: result.updated, skipped: result.skipped }) : t('qualify.done'), 'success')
      onDone?.()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const base = 'pressable inline-flex min-w-0 items-center gap-1.5 rounded-full px-3 py-1 text-[0.875rem] font-semibold transition-colors disabled:opacity-50'
  const busy = send.isPending || ids.length === 0

  return (
    <div className={cn('flex min-w-0 flex-wrap items-center gap-1.5', className)} data-testid={testId} role="group" aria-label={t('qualify.title')}>
      <button
        type="button"
        disabled={busy}
        aria-pressed={status === 'qualified'}
        data-testid={`${testId}-yes`}
        onClick={() => send.mutate({ decision: 'qualified' })}
        className={cn(base, status === 'qualified'
          ? 'bg-[var(--color-status-won)] text-white'
          : 'bg-[color-mix(in_srgb,var(--color-status-won)_14%,transparent)] text-[var(--color-status-won)]')}
      >
        <Check className="size-4 shrink-0" aria-hidden />
        <span className="truncate">{t('qualify.yes')}</span>
      </button>
      <button
        type="button"
        disabled={busy}
        aria-pressed={choosing || status === 'not_qualified'}
        aria-expanded={choosing}
        data-testid={`${testId}-no`}
        onClick={() => setChoosing((v) => !v)}
        className={cn(base, choosing || status === 'not_qualified'
          ? 'bg-[var(--color-status-lost)] text-white'
          : 'bg-[color-mix(in_srgb,var(--color-status-lost)_14%,transparent)] text-[var(--color-status-lost)]')}
      >
        <X className="size-4 shrink-0" aria-hidden />
        <span className="truncate">{t('qualify.no')}</span>
      </button>

      {choosing && (
        <div className="flex w-full min-w-0 flex-wrap items-center gap-1" role="group" aria-label={t('qualify.why')} data-testid={`${testId}-reasons`}>
          <span className="t-caption me-1 shrink-0">{t('qualify.why')}</span>
          {NOT_QUALIFIED_REASONS.map((reason) => (
            <button
              key={reason}
              type="button"
              disabled={send.isPending}
              data-testid={`${testId}-reason-${reason}`}
              title={t(`qualify.reason.${reason}`)}
              onClick={() => send.mutate({ decision: 'not_qualified', reason })}
              className="pressable max-w-40 truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]"
            >
              {t(`qualify.reason.${reason}`)}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
