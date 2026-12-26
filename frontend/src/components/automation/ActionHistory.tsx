import { useState } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardGrid, Button, EmptyState, Skeleton } from '@/components/ui'
import { decideHistory, fetchHistory, type HistoryResult } from '@/features/automation'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { REASONS } from '@/features/messaging'
import { RunCard } from '@/components/automation/RunCard'
import { apiDownload } from '@/lib/api'
import { cn } from '@/lib/cn'

const RESULTS: Array<HistoryResult | ''> = ['', 'completed', 'recovered', 'waiting', 'needs_human', 'failed', 'skipped']

/**
 * Everything automation did, waits to do, or decided against — newest first,
 * one line each: when, who, which rule, what, on which channel, what changed,
 * and how it ended. The proof that no step happened silently.
 */
export function ActionHistory({ initialResult = '', initialReason = '', initialRule = '', window: initialWindow = 0, pending: initialPending = false }: { initialResult?: HistoryResult | ''; initialReason?: string; initialRule?: string; window?: number; pending?: boolean }) {
  const { t, i18n } = useTranslation()
  const [result, setResult] = useState<HistoryResult | ''>(initialResult)
  const [reason, setReason] = useState(initialReason)
  // Narrowed to one rule when opened from its alert; cleared by the chip.
  const [rule, setRule] = useState(initialRule)
  const [page, setPage] = useState(1)
  // Narrowed to the last N days and the unanswered recommendations when opened from a home card; cleared by the chip.
  const [narrow, setNarrow] = useState({ window: initialWindow, pending: initialPending })

  const { data, isLoading } = useQuery({
    queryKey: ['automation-history', result, reason, rule, narrow, page],
    queryFn: () => fetchHistory({ result, page, rule, reason: result === 'failed' ? reason : '', window: narrow.window || undefined, pending: narrow.pending ? 1 : undefined }),
    placeholderData: keepPreviousData,
  })

  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const decide = useMutation({
    mutationFn: ({ id, decision }: { id: string; decision: 'approve' | 'ignore' | 'retry' }) => decideHistory(id, decision),
    onSuccess: (outcome) => toast(outcome.description ?? t('common.saved'), outcome.result === 'failed' ? 'error' : 'success'),
    onError: (e) => toast(translateError(e), 'error'),
    // Refetched either way: a refusal means somebody else answered first.
    onSettled: () => void queryClient.invalidateQueries({ queryKey: ['automation-history'] }),
  })

  const time = (iso: string | null) =>
    iso ? new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(iso)) : '—'

  return (
    <div className="space-y-3" data-testid="action-history">
      <div className="flex flex-wrap items-center gap-1.5" role="tablist" aria-label={t('automation.history.filter')}>
        {RESULTS.map((key) => (
          <button
            key={key || 'all'}
            type="button"
            role="tab"
            aria-selected={result === key}
            onClick={() => { setResult(key); setReason(''); setNarrow({ window: 0, pending: false }); setPage(1) }}
            className={cn(
              'rounded-full px-3 py-1.5 text-[0.9375rem] font-medium',
              result === key ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] shadow-[var(--shadow-card)] hover:text-[var(--color-ink)]',
            )}
            data-testid={`history-filter-${key || 'all'}`}
          >
            {t(key ? `automation.result.${key}` : 'automation.history.all')}
          </button>
        ))}
        {rule && (
          <button type="button" onClick={() => { setRule(''); setPage(1) }} className="inline-flex items-center gap-1 rounded-full bg-[var(--brand-soft)] px-3 py-1.5 text-[0.9375rem] font-medium text-[var(--brand-text)]" data-testid="history-rule-chip" title={t('automation.history.clearRule')} aria-label={t('automation.history.clearRule')}>
            <span className="max-w-[12rem] truncate">{data?.entries[0]?.rule ?? t('automation.history.rule')}</span>
            <X className="size-3.5" aria-hidden />
          </button>
        )}
        <button
          type="button"
          onClick={() => void apiDownload('/automation/history/export', { result, rule, reason: result === 'failed' ? reason : '', window: narrow.window || undefined, pending: narrow.pending ? 1 : undefined }, 'automation-history.csv').catch((e) => toast(translateError(e), 'error'))}
          className="ms-auto inline-flex size-9 items-center justify-center rounded-full bg-[var(--color-surface)] text-[var(--color-ink-muted)] shadow-[var(--shadow-card)] hover:text-[var(--color-ink)]"
          title={t('automation.history.export')} aria-label={t('automation.history.export')} data-testid="history-export"
        >
          <Download className="size-4" aria-hidden />
        </button>
      </div>

      {narrow.window > 0 && (
        <button type="button" onClick={() => { setNarrow({ window: 0, pending: false }); setPage(1) }} data-testid="history-window"
          className="inline-flex w-fit items-center gap-1 rounded-full bg-[var(--brand-soft)] px-2.5 py-1 text-[0.8125rem] font-medium text-[var(--brand-text)]" title={t('automation.history.clearWindow')}>
          {t('automation.history.lastDays', { count: narrow.window })}<X className="size-3.5" aria-hidden />
        </button>
      )}

      {result === 'failed' && (
        <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label={t('messaging.reasonFilter')} data-testid="history-reasons">
          {['', ...REASONS].map((key) => (
            <button key={key || 'any'} type="button" role="radio" aria-checked={reason === key} onClick={() => { setReason(key); setPage(1) }}
              className={cn('rounded-full px-2.5 py-1 text-[0.8125rem] font-medium', reason === key ? 'bg-[var(--brand-soft)] text-[var(--brand-text)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
              data-testid={`history-reason-${key || 'any'}`}>
              {key ? t(`messaging.reason.${key}`) : t('automation.history.all')}
            </button>
          ))}
        </div>
      )}

      {isLoading ? (
        <div className="grid gap-2 sm:grid-cols-2"><Skeleton className="h-40" /><Skeleton className="h-40" /></div>
      ) : (data?.entries.length ?? 0) === 0 ? (
        <div className="rounded-[var(--radius-card)] bg-[var(--color-surface)] p-6 shadow-[var(--shadow-card)]"><EmptyState title={t('automation.history.empty')} body={t('automation.history.emptyHint')} /></div>
      ) : (
        <BoardGrid min="20rem" testId="history-rows" className="!auto-rows-auto">
          {data!.entries.map((entry) => (
            <RunCard key={entry.id} entry={entry} time={time} deciding={decide.isPending && decide.variables?.id === entry.id} busy={decide.isPending} onDecide={(id, decision) => decide.mutate({ id, decision })} />
          ))}
        </BoardGrid>
      )}

      {data && data.meta.last_page > 1 && (
        <div className="flex items-center justify-center gap-2">
          <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.previous')}</Button>
          <span className="t-caption tabular-nums">{page} / {data.meta.last_page}</span>
          <Button size="sm" variant="outline" disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</Button>
        </div>
      )}
    </div>
  )
}
