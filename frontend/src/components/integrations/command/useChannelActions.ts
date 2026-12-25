import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { retryableOf, retryFailures, setSourceActive, testConnection, type HubChannel, type HubFailure } from '@/features/integrationHub'
import { useApiError } from '@/hooks/useApiError'
import { apiPost } from '@/lib/api'
import { useUi } from '@/stores/ui'

/**
 * The actions a channel card can take, through the paths each channel's own screen already uses: retry the rows that failed, ask the
 * sheets, test the connection, pause or resume a pulled source. Nothing here is a second implementation.
 */
export function useChannelActions(failures: HubFailure[]) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['integration-hub'] }).then(() => queryClient.invalidateQueries({ queryKey: ['integration-health'] }))

  const retry = useMutation({
    mutationFn: retryFailures,
    onSuccess: ({ results }) => {
      const ok = results.filter((r) => r.ok).length
      toast(t('ihub.retried', { ok, n: results.length }), ok === results.length ? 'success' : 'error')
      void refresh()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const syncSheets = useMutation({
    mutationFn: () => apiPost('/integrations/sync', {}),
    onSuccess: () => { toast(t('ihub.retryQueued'), 'success'); void refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const test = useMutation({
    mutationFn: testConnection,
    onSuccess: (ok) => { toast(t(ok ? 'ihub.testOk' : 'ihub.testFailed'), ok ? 'success' : 'error'); void refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const toggle = useMutation({
    mutationFn: ({ uuid, active }: { uuid: string; active: boolean }) => setSourceActive(uuid, active),
    onSuccess: (_, { active }) => { toast(t(active ? 'ihub.resumed' : 'ihub.paused'), 'success'); void refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  /** Runs the channel's "retry"/"test"/"resume" action. Connecting and reconnecting are the caller's: they open the wizard or the drawer. */
  function run(channel: HubChannel) {
    if (channel.action === 'test') return test.mutate(channel)
    if (channel.action === 'resume' && channel.integration_id) return toggle.mutate({ uuid: channel.integration_id, active: true })
    if (channel.action !== 'retry') return

    const ids = retryableOf(failures, channel.key).map((f) => f.id)

    if (ids.length > 0) return retry.mutate(ids)
    if (channel.key === 'google_sheets') return syncSheets.mutate()
    if (channel.integration_id) retry.mutate([`integration:${channel.integration_id}`])
  }

  return {
    run,
    retry: (ids: string[]) => retry.mutate(ids),
    pause: (channel: HubChannel) => channel.integration_id && toggle.mutate({ uuid: channel.integration_id, active: false }),
    pending: retry.isPending || syncSheets.isPending || toggle.isPending || test.isPending,
    retrying: retry.isPending,
  }
}
