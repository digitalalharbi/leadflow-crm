import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, RotateCw, Skull, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { apiGet, apiPost } from '@/lib/api'
import { formatRelative } from '@/lib/format'
import { useUi } from '@/stores/ui'

export interface DeadLetter { id: string; channel: string; row_key: string; reason: string; attempts: number; last_failed_at: string | null }

/**
 * Rows a source delivered that stayed unreadable after five tries, one chip each. Trying again is two named steps inside the
 * product (try again, then confirm), because it pulls the source: what was already taken is skipped, nothing is created twice.
 * Nothing renders while there are none.
 */
export function DeadLetters({ channel }: { channel: string }) {
  const { t, i18n } = useTranslation()
  const client = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [pending, setPending] = useState<string[] | null>(null)

  const list = useQuery({
    queryKey: ['integration-hub', 'dead-letters', channel],
    queryFn: () => apiGet<{ dead_letters: DeadLetter[] }>(`/integrations/hub/dead-letters?channel=${encodeURIComponent(channel)}`).then((r) => r.dead_letters),
  })

  const retry = useMutation({
    mutationFn: (ids: string[]) => apiPost<{ results: { id: string; ok: boolean; result: string }[] }>('/integrations/hub/dead-letters/retry', { ids }),
    onSuccess: ({ results }) => {
      const ok = results.filter((r) => r.ok).length
      toast(t('deadLetters.done', { ok, n: results.length }), ok === results.length ? 'success' : 'error')
      setPending(null)
      void client.invalidateQueries({ queryKey: ['integration-hub'] })
    },
    onError: (caught) => { setPending(null); toast(translateError(caught), 'error') },
  })

  const rows = list.data ?? []
  if (rows.length === 0) return null

  const confirming = (ids: string[]) => pending !== null && pending.length === ids.length && pending.every((id) => ids.includes(id))

  const step = (ids: string[], label: string, testId: string) => confirming(ids) ? (
    <span className="inline-flex gap-1">
      <Button size="sm" loading={retry.isPending} onClick={() => retry.mutate(ids)} icon={<Check className="size-3.5" />} data-testid={`${testId}-confirm`}>{t('deadLetters.confirm')}</Button>
      <Button size="sm" variant="outline" onClick={() => setPending(null)} icon={<X className="size-3.5" />} aria-label={t('deadLetters.cancel')} />
    </span>
  ) : (
    <Button size="sm" variant="outline" onClick={() => setPending(ids)} icon={<RotateCw className="size-3.5" />} data-testid={testId}>{label}</Button>
  )

  return (
    <div className="space-y-2 rounded-xl border border-[var(--color-danger)]/30 p-3" data-testid="dead-letters">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="inline-flex items-center gap-1.5 text-[0.875rem] font-semibold"><Skull className="size-4 text-[var(--color-danger)]" aria-hidden />{t('deadLetters.title')} <span className="tabular-nums">{rows.length}</span></span>
        {rows.length > 1 && step(rows.map((r) => r.id), t('deadLetters.retryAll', { n: rows.length }), 'dead-retry-all')}
      </div>
      <div className="grid grid-cols-1 gap-1.5 min-[480px]:grid-cols-2">
        {rows.map((r) => (
          <div key={r.id} className="flex min-w-0 items-center gap-2 rounded-lg bg-[var(--color-chrome-fill)] px-2 py-1.5 text-[0.8125rem]" data-testid="dead-row">
            <span className="min-w-0 flex-1 truncate" title={`${r.reason} — ${r.row_key}`}>{r.reason}</span>
            <span className="shrink-0 tabular-nums text-[var(--color-ink-muted)]" title={formatRelative(r.last_failed_at, i18n.language)}>{t('deadLetters.tries', { n: r.attempts })}</span>
            {step([r.id], t('deadLetters.retry'), `dead-retry-${r.row_key}`)}
          </div>
        ))}
      </div>
    </div>
  )
}
