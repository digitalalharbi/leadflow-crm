import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Download, RefreshCw, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CatchUpPanel } from '@/components/integrations/CatchUpPanel'
import { Button } from '@/components/ui'
import { categoryOfText } from '@/features/integrationCommand'
import { useApiError } from '@/hooks/useApiError'
import { apiPost } from '@/lib/api'
import { useUi } from '@/stores/ui'
import type { SyncResult } from '@/types/api'

/**
 * What a pulled source can do now: read it, bring older leads, ask whether it answers. The answer is a sentence on a toast: the counts, or
 * the category of the failure (never a bare "failed"). All three use the endpoints the source's own card always used.
 */
export function SourceTools({ integrationId, provider }: { integrationId: string; provider: string }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const refresh = () => { void queryClient.invalidateQueries({ queryKey: ['integration-hub'] }); void queryClient.invalidateQueries({ queryKey: ['sync-runs'] }) }

  const sync = useMutation({
    mutationFn: () => apiPost<{ result: SyncResult }>(`/integrations/${integrationId}/sync`, {}),
    onSuccess: ({ result }) => {
      refresh()
      if (result.error) toast(`${t(`icmd.cat.${categoryOfText(result.error)}`)} — ${result.error}`, 'error')
      else toast(t('icmd.syncDone', { fetched: result.fetched, created: result.created, duplicates: result.duplicates, failed: result.failed }), result.failed > 0 ? 'error' : 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const history = useMutation({
    mutationFn: () => apiPost<{ queued: boolean }>(`/integrations/${integrationId}/history`, {}),
    onSuccess: () => toast(t('integrations.historyQueued'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const probe = useMutation({
    mutationFn: () => apiPost<{ ok: boolean; fetched: number; error: string | null }>(`/integrations/${integrationId}/test`, {}),
    onSuccess: (r) => toast(r.ok ? t('ihub.testOk') : `${t(`icmd.cat.${categoryOfText(r.error ?? '')}`)}${r.error ? ` — ${r.error}` : ''}`, r.ok ? 'success' : 'error'),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <section className="space-y-2" data-testid={`source-tools-${provider}`}>
      <div className="flex flex-wrap gap-1.5">
        <Button size="sm" icon={<RefreshCw className="size-3.5" />} loading={sync.isPending} onClick={() => sync.mutate()} data-testid="tool-sync">{t('icmd.tool.sync')}</Button>
        <Button size="sm" variant="outline" icon={<Download className="size-3.5" />} loading={history.isPending} onClick={() => history.mutate()} data-testid="tool-history">{t('icmd.tool.history')}</Button>
        <Button size="sm" variant="outline" icon={<ShieldCheck className="size-3.5" />} loading={probe.isPending} onClick={() => probe.mutate()} data-testid="tool-test">{t('icmd.tool.test')}</Button>
      </div>
      <CatchUpPanel integrationId={integrationId} provider={provider} />
    </section>
  )
}
