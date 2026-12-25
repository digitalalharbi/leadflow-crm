import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Bot, Eye, KeyRound, Lock, Pencil, Send, ShieldCheck, Trash2, Wallet } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, Button, Card, ErrorState, PageHeader, Skeleton } from '@/components/ui'
// Not the boards index: this page is in the first bundle, and the index brings every chart with it.
import { OptionChips } from '@/components/boards/FilterChips'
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

  const ASKS = [
    { key: 'send', icon: Send },
    { key: 'spend', icon: Wallet },
    { key: 'access', icon: KeyRound },
    { key: 'delete', icon: Trash2 },
  ] as const

  return (
    <div className="mx-auto max-w-md space-y-3" data-testid="connect-assistant">
      <PageHeader title={t('assistant.title', { name: asked.data.name })} />
      <BoardCard
        testId="assistant-card"
        tone={write ? 'warn' : 'good'}
        icon={Bot}
        title={asked.data.name}
        subtitle={asked.data.host}
        badge={<span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" title={t('assistant.goesTo')}>{t(`assistant.mode.${write ? 'write' : 'read'}`)}</span>}
        what={t('assistant.reads')}
        whatIcon={Eye}
        decisionTestId="assistant-decision"
        decision={write ? t('assistant.writesShort') : t('assistant.readOnly')}
        decisionIcon={write ? Pencil : ShieldCheck}
        foot={
          <>
            <OptionChips
              label={t('assistant.access')}
              options={[{ key: 'read', label: t('assistant.mode.read') }, { key: 'write', label: t('assistant.mode.write') }]}
              value={write ? 'write' : 'read'}
              onChange={(key) => setWrite(key === 'write')}
              testId="assistant-access"
              className="w-full basis-full"
            />
            <div className="flex w-full basis-full gap-2">
              <Button className="flex-1" loading={approve.isPending} onClick={() => approve.mutate()} data-testid="assistant-approve">{t('assistant.approve')}</Button>
              <Button variant="ghost" onClick={() => window.location.assign(deny)} data-testid="assistant-deny">{t('assistant.deny')}</Button>
            </div>
          </>
        }
      />
      <section className="rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid="assistant-waits">
        <p className="mb-2 flex items-center gap-1.5 text-[0.875rem] font-semibold"><Lock className="size-4 shrink-0 text-[var(--color-warning)]" aria-hidden />{t('assistant.waits')}</p>
        <div className="flex flex-wrap gap-1.5">
          {ASKS.map(({ key, icon: Icon }) => (
            <span key={key} className="inline-flex items-center gap-1.5 rounded-full bg-[var(--status-warn-bg)] px-2.5 py-1 text-[0.8125rem] font-medium text-[var(--status-warn-ink)]" data-testid={`assistant-waits-${key}`}>
              <Icon className="size-3.5" aria-hidden />{t(`assistant.ask.${key}`)}
            </span>
          ))}
        </div>
      </section>
    </div>
  )
}
