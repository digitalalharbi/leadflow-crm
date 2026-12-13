import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, ErrorState, PageHeader, Skeleton } from '@/components/ui'
import { apiGet, apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/**
 * "Claude wants to connect": who is asking, where the answer goes, and what it may do. Nothing is granted until the
 * button is pressed; the server checks the request again.
 */
export function ConnectAssistantPage() {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [params] = useSearchParams()
  const [write, setWrite] = useState(false)
  const request = {
    client_id: params.get('client_id') ?? '',
    redirect_uri: params.get('redirect_uri') ?? '',
    code_challenge: params.get('code_challenge') ?? '',
    state: params.get('state') ?? undefined,
  }
  const asked = useQuery({
    queryKey: ['assistant-approval', request.client_id, request.redirect_uri],
    queryFn: () => apiGet<{ name: string; host: string }>('/assistant-approval', { client_id: request.client_id, redirect_uri: request.redirect_uri }),
    retry: false,
  })
  const approve = useMutation({
    mutationFn: () => apiPost<{ redirect: string }>('/assistant-approval', { ...request, write }),
    onSuccess: (result) => window.location.assign(result.redirect),
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (asked.isLoading) return <Skeleton className="h-64" />
  if (asked.isError || !asked.data) return <Card><ErrorState message={translateError(asked.error)} /></Card>

  const deny = `${request.redirect_uri}${request.redirect_uri.includes('?') ? '&' : '?'}${new URLSearchParams({ error: 'access_denied', ...(request.state ? { state: request.state } : {}) })}`

  return (
    <div className="mx-auto max-w-md space-y-3" data-testid="connect-assistant">
      <PageHeader title={t('assistant.title', { name: asked.data.name })} />
      <Card>
        <CardBody className="space-y-3">
          <p className="t-caption">{t('assistant.goesTo')} <bdi dir="ltr" className="font-semibold">{asked.data.host}</bdi></p>
          <p className="flex items-start gap-2 text-sm"><ShieldCheck className="mt-0.5 size-4 shrink-0 text-[var(--brand)]" aria-hidden />{t('assistant.reads')}</p>
          <label className="flex min-h-11 items-center gap-2 text-sm">
            <input type="checkbox" checked={write} onChange={(e) => setWrite(e.target.checked)} className="size-4 accent-[var(--brand)]" data-testid="assistant-write" />
            {t('assistant.writes')}
          </label>
          <p className="t-caption">{t('assistant.never')}</p>
          <div className="flex gap-2">
            <Button className="flex-1" loading={approve.isPending} onClick={() => approve.mutate()} data-testid="assistant-approve">{t('assistant.approve')}</Button>
            <Button variant="ghost" onClick={() => window.location.assign(deny)}>{t('assistant.deny')}</Button>
          </div>
        </CardBody>
      </Card>
    </div>
  )
}
