import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Clock } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, CompactList, CompactRow } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { apiGet, apiPost } from '@/lib/api'
import { formatNumber } from '@/lib/format'
import { useUi } from '@/stores/ui'

type Kind = 'sender' | 'safe' | 'unknown'
type Decision = 'keep' | 'review_later'

interface StaleClass { job: string; count: number; oldest_age_seconds: number | null; max_attempts: number; kind: Kind; decision: Decision | null }
interface StaleReport { queue: string; sampled: number; waiting: number; classes: StaleClass[] }

const KIND_TONE = { sender: 'warn', safe: 'good', unknown: 'neutral' } as const

/**
 * What waits on one queue, by job class, and the owner's call for each: keep it, or mark it for a later action. This
 * only records the decision in the platform trail; nothing is deleted or replayed from here, and a sender class is named
 * as one so the owner knows a replay could reach a customer. Another window is not needed: one row per class.
 */
export function StaleJobsPanel({ queue }: { queue: string }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const key = ['platform-queue-stale', queue]
  const q = useQuery({ queryKey: key, queryFn: () => apiGet<{ report: StaleReport | null }>(`/super-admin/queue-health/${queue}/stale`) })
  const decide = useMutation({
    mutationFn: (v: { job: string; decision: Decision }) => apiPost(`/super-admin/queue-health/${queue}/stale/decision`, { ...v, confirm: true }),
    onSuccess: () => { toast(t('queueBoard.stale.saved'), 'success'); void queryClient.invalidateQueries({ queryKey: key }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const report = q.data?.report
  if (!report || report.classes.length === 0) return null

  const age = (s: number | null) => (s === null ? '—' : s < 3600 ? t('queueBoard.age.m', { n: Math.round(s / 60) }) : s < 86400 ? t('queueBoard.age.h', { n: Math.round(s / 3600) }) : t('queueBoard.age.d', { n: Math.round(s / 86400) }))

  return (
    <div className="space-y-1" data-testid={`stale-${queue}`}>
      <p className="text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">{t('queueBoard.stale.title', { queue })}</p>
      <CompactList>
        {report.classes.map((c) => (
          <CompactRow
            key={c.job}
            testId={`stale-class-${c.job}`}
            title={c.job}
            tone={KIND_TONE[c.kind]}
            mark={t(`queueBoard.stale.kind.${c.kind}`)}
            subtitle={`${t(`queueBoard.stale.kind.${c.kind}`)} · ${age(c.oldest_age_seconds)} · ${t('queueBoard.attempts', { count: c.max_attempts })}${c.decision ? ` · ${t(`queueBoard.stale.decision.${c.decision}`)}` : ''}`}
            figure={formatNumber(c.count, i18n.language)}
          >
            <span className="flex shrink-0 gap-1">
              <Button size="sm" variant={c.decision === 'keep' ? 'primary' : 'secondary'} icon={<Check className="size-4" />} disabled={decide.isPending} onClick={() => decide.mutate({ job: c.job, decision: 'keep' })} aria-label={t('queueBoard.stale.keep')} data-testid={`stale-keep-${c.job}`}><span className="hidden sm:inline">{t('queueBoard.stale.keep')}</span></Button>
              <Button size="sm" variant={c.decision === 'review_later' ? 'primary' : 'secondary'} icon={<Clock className="size-4" />} disabled={decide.isPending} onClick={() => decide.mutate({ job: c.job, decision: 'review_later' })} aria-label={t('queueBoard.stale.later')} data-testid={`stale-later-${c.job}`}><span className="hidden sm:inline">{t('queueBoard.stale.later')}</span></Button>
            </span>
          </CompactRow>
        ))}
      </CompactList>
    </div>
  )
}
