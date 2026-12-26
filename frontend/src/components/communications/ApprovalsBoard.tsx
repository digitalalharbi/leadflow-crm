import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Mail, MessageCircle, ShieldCheck, Users, X } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { decideHistory, fetchHistory, type HistoryEntry } from '@/features/automation'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { useUi } from '@/stores/ui'

const MARK: Record<string, { Icon: LucideIcon; color: string }> = {
  whatsapp: { Icon: MessageCircle, color: 'var(--color-status-won)' },
  email: { Icon: Mail, color: 'var(--color-status-new)' },
}
const WEEK_MS = 7 * 24 * 60 * 60 * 1000

/**
 * Everything that waits for a person's yes before it can reach a customer, one card each: who and on which channel, what
 * the assistant or rule wants to do, then the decision in the state's colour. Approving sends nothing by itself here —
 * it goes through the same server checks every send meets — and ignoring leaves a record. Nothing in this queue is
 * ever sent without a person pressing the one button.
 */
export function ApprovalsBoard() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['communications-approvals'], queryFn: () => fetchHistory({ result: 'needs_human' }), refetchInterval: 60_000 })
  const decide = useMutation({
    mutationFn: ({ id, decision }: { id: string; decision: 'approve' | 'ignore' }) => decideHistory(id, decision),
    onSuccess: (outcome, { decision }) => toast(outcome.description ?? t(decision === 'approve' ? 'centre.approvals.approved' : 'centre.approvals.ignored'), outcome.result === 'failed' ? 'error' : 'success'),
    onError: (error) => toast(translateError(error), 'error'),
    // Refetched either way: a refusal means somebody else answered first.
    onSettled: () => { void queryClient.invalidateQueries({ queryKey: ['communications-approvals'] }); void queryClient.invalidateQueries({ queryKey: ['communications-centre'] }) },
  })

  if (isLoading) return <Skeleton className="h-24" />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const cutoff = Date.now() - WEEK_MS
  const entries = data.entries.filter((entry: HistoryEntry) => entry.can_approve && (!entry.at || new Date(entry.at).getTime() >= cutoff))

  if (entries.length === 0) {
    return <div data-testid="approvals-empty"><EmptyState icon={<ShieldCheck className="size-6" />} title={t('centre.approvals.empty')} /></div>
  }

  return (
    <CompactList testId="approvals-board" label={t('centre.approvals.approve')}>
      {entries.map((entry: HistoryEntry) => {
        const mark = (entry.channel && MARK[entry.channel]) || { Icon: Users, color: 'var(--brand)' }
        const busy = decide.isPending && decide.variables?.id === entry.id

        return (
          <CompactRow
            key={entry.id} testId="approval-card" tone="warn" icon={mark.Icon}
            mark={t('centre.required.approve_one')}
            title={entry.lead?.name ?? '—'}
            subtitle={entry.description ?? t(`automation.action_.${entry.action}`, { defaultValue: entry.action_words })}
            figure={<span className="text-[0.75rem] font-normal text-[var(--color-ink-3)]">{entry.at ? formatRelative(entry.at, i18n.language) : '—'}</span>}
            action={(
              <span className="flex items-center gap-1">
                <button type="button" disabled={decide.isPending} onClick={() => decide.mutate({ id: entry.id, decision: 'approve' })} className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3 text-[0.8125rem] font-semibold text-[var(--brand-ink)] disabled:opacity-60" data-testid="approval-approve" aria-busy={busy}>
                  <Check className="size-4" aria-hidden />{t('centre.approvals.approve')}
                </button>
                <button type="button" disabled={decide.isPending} onClick={() => decide.mutate({ id: entry.id, decision: 'ignore' })} className="pressable inline-flex size-9 items-center justify-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] disabled:opacity-60" data-testid="approval-ignore" aria-label={t('centre.approvals.ignore')} title={t('centre.approvals.ignore')}>
                  <X className="size-4" aria-hidden />
                </button>
              </span>
            )}
          />
        )
      })}
    </CompactList>
  )
}
