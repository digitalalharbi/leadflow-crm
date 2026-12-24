import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Copy, Globe, Plus, RefreshCw, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { Button, ErrorState, Input, Skeleton } from '@/components/ui'
import { ApiError } from '@/lib/api'
import { claimLandingDomain, fetchLandingDomains, removeLandingDomain, verifyLandingDomain, type LandingDomainInfo } from '@/features/hub'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'

const TONE: Record<LandingDomainInfo['status'], string> = {
  pending: 'bg-[color-mix(in_srgb,var(--color-warning)_18%,transparent)] text-[var(--color-warning)]',
  verified: 'bg-[color-mix(in_srgb,var(--color-success)_16%,transparent)] text-[var(--color-success)]',
  lapsed: 'bg-[color-mix(in_srgb,var(--color-status-lost)_14%,transparent)] text-[var(--color-status-lost)]',
}

/**
 * A custom domain for this page: claim it, publish one TXT record, press verify. That proves the name is yours and nothing more —
 * serving the page on it and its certificate are an external step, said so on every card (`BLOCKED_EXTERNAL`), never implied.
 */
export function DomainPanel({ formId, canEdit }: { formId: string; canEdit: boolean }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [host, setHost] = useState('')
  const [problem, setProblem] = useState<string | null>(null)
  const key = ['landing-domains', formId]
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: key, queryFn: () => fetchLandingDomains(formId) })

  const claim = useMutation({
    mutationFn: () => claimLandingDomain({ hostname: host.trim(), form_id: formId }),
    onSuccess: () => { setHost(''); setProblem(null); void queryClient.invalidateQueries({ queryKey: key }) },
    onError: (caught) => {
      const first = caught instanceof ApiError ? caught.errors?.hostname?.[0] : undefined
      if (first) setProblem(t(`hub.domains.problem.${first}`, { defaultValue: t('hub.domains.problem.invalid') }))
      else toast(translateError(caught), 'error')
    },
  })

  const verify = useMutation({
    mutationFn: (id: string) => verifyLandingDomain(id),
    onSuccess: ({ result }) => { void queryClient.invalidateQueries({ queryKey: key }); toast(t(`hub.domains.result.${result}`), result === 'ok' ? 'success' : 'info') },
    onError: (caught) => toast(caught instanceof ApiError && caught.status === 429 ? t('hub.domains.wait') : translateError(caught), 'error'),
  })

  const remove = useMutation({
    mutationFn: (id: string) => removeLandingDomain(id),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: key }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const copy = (text: string) => { void navigator.clipboard?.writeText(text).then(() => toast(t('tracking.copied'), 'success')) }

  return (
    <section className="space-y-2" data-testid="page-domains">
      <h3 className="inline-flex items-center gap-1.5 font-semibold"><Globe className="size-4" aria-hidden />{t('hub.domains.title')}<Hint text={t('hub.domains.hint')} /></h3>

      {canEdit && (
        <div className="flex items-end gap-2">
          <Input containerClassName="flex-1" label={t('hub.domains.host')} dir="ltr" placeholder="offers.example.com" value={host} error={problem ?? undefined}
            onChange={(e) => { setHost(e.target.value); setProblem(null) }} onKeyDown={(e) => { if (e.key === 'Enter' && host.trim()) claim.mutate() }} data-testid="domain-host" />
          <Button size="sm" variant="secondary" icon={<Plus className="size-4" />} loading={claim.isPending} disabled={!host.trim()} onClick={() => claim.mutate()} aria-label={t('hub.domains.claim')} data-testid="domain-claim" />
        </div>
      )}

      {isLoading ? <Skeleton className="h-16" /> : isError ? <ErrorState onRetry={() => void refetch()} /> : (data ?? []).length === 0 ? (
        <p className="text-[0.9375rem] text-[var(--color-ink-subtle)]" data-testid="domains-empty">{t('hub.domains.empty')}</p>
      ) : (
        <ul className="space-y-2" data-testid="domain-list">
          {data!.map((d) => (
            <li key={d.id} className="min-w-0 rounded-2xl border border-[var(--color-line)] p-3" data-testid={`domain-${d.id}`} data-state={d.status}>
              <div className="flex items-center justify-between gap-2">
                <span className="min-w-0 truncate font-extrabold" dir="ltr" title={d.hostname}>{d.hostname}</span>
                <span className={cn('inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-bold', TONE[d.status])} data-testid={`domain-status-${d.id}`}>
                  {d.status === 'verified' && <Check className="size-3" aria-hidden />}{t(`hub.domains.status.${d.status}`)}
                </span>
              </div>
              {d.status !== 'verified' && (
                <div className="mt-2 space-y-1" data-testid={`domain-record-${d.id}`}>
                  {([['name', d.record.name], ['value', d.record.value]] as const).map(([k, v]) => (
                    <div key={k} className="flex items-center gap-2">
                      <span className="t-caption w-14 shrink-0">{k === 'name' ? t('hub.domains.recordName') : t('hub.domains.recordValue')}</span>
                      <code className="min-w-0 flex-1 truncate rounded-lg bg-[var(--color-surface-muted)] px-2 py-1 text-[0.8125rem]" dir="ltr" title={v}>{v}</code>
                      <Button size="sm" variant="ghost" icon={<Copy className="size-4" />} aria-label={t('tracking.copy')} onClick={() => copy(v)} />
                    </div>
                  ))}
                </div>
              )}
              <div className="mt-2 flex flex-wrap items-center gap-2">
                <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-bold" data-testid={`domain-service-${d.id}`} dir="ltr">{d.service}<Hint text={t('hub.domains.serviceHint')} /></span>
                {canEdit && <Button size="sm" variant="secondary" icon={<RefreshCw className="size-4" />} loading={verify.isPending && verify.variables === d.id} onClick={() => verify.mutate(d.id)} data-testid={`domain-verify-${d.id}`}>{t('hub.domains.verify')}</Button>}
                {canEdit && <Button size="sm" variant="ghost" icon={<Trash2 className="size-4" />} onClick={() => remove.mutate(d.id)} aria-label={t('common.delete')} data-testid={`domain-remove-${d.id}`} />}
              </div>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
