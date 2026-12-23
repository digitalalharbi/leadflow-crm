import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BellRing, Zap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Skeleton } from '@/components/ui'
import { fetchLinkedInNotifications, subscribeLinkedInNotifications } from '@/features/adConnections'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatRelative } from '@/lib/format'

/**
 * LinkedIn can tell the platform the moment a lead form is filled, instead of waiting for the next pull.
 * One press asks for it; the state is a chip, the explanation a tooltip.
 */
export function LinkedInRealtime() {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const { data, isLoading, isError } = useQuery({ queryKey: ['linkedin-notifications'], queryFn: fetchLinkedInNotifications, retry: false })

  const subscribe = useMutation({
    mutationFn: subscribeLinkedInNotifications,
    onSuccess: () => {
      toast(t('adConnections.linkedinRealtime.done'), 'success')
      void queryClient.invalidateQueries({ queryKey: ['linkedin-notifications'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <Skeleton className="h-9" />
  if (isError || !data) return null

  return (
    <div className="flex flex-wrap items-center gap-2" data-testid="linkedin-realtime">
      <span
        className="inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]"
        title={data.available ? t('adConnections.linkedinRealtime.hint') : t('adConnections.linkedinRealtime.unavailableHint')}
        data-state={data.subscribed_at ? 'on' : data.available ? 'off' : 'unavailable'}
        data-testid="linkedin-realtime-state"
      >
        <Zap className="size-3.5" aria-hidden />
        {data.subscribed_at
          ? t('adConnections.linkedinRealtime.on', { when: formatRelative(data.subscribed_at, i18n.language) })
          : t(data.available ? 'adConnections.linkedinRealtime.off' : 'adConnections.linkedinRealtime.unavailable')}
      </span>
      {data.available && (
        <Button size="sm" variant="outline" icon={<BellRing className="size-4" />} loading={subscribe.isPending} onClick={() => subscribe.mutate()} data-testid="linkedin-realtime-subscribe">
          {data.subscribed_at ? t('adConnections.linkedinRealtime.again') : t('adConnections.linkedinRealtime.enable')}
        </Button>
      )}
    </div>
  )
}
