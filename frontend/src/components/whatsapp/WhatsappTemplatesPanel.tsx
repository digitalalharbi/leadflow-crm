import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { RefreshCw, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Badge, Button, Skeleton } from '@/components/ui'
import { LoadFailedStrip } from '@/components/messaging/LoadFailedStrip'
import { OptionChips } from '@/components/boards/FilterChips'
import { fetchMessageTemplates, fetchProviderTemplates, updateMessageTemplate, validateTemplate } from '@/features/conversations'
import { projectListQuery } from '@/features/leads'
import { ApiError } from '@/lib/api'
import type { ProviderTemplate, TemplateValidation } from '@/types/api'
import { NoAccessNote } from './NoAccessNote'

const TONE = { validated: 'success', unproven: 'warning', invalid: 'danger', none: 'neutral' } as const

export function ValidationChip({ value }: { value: TemplateValidation | undefined }) {
  const { t } = useTranslation()
  const key = value === 'validated' ? 'verified' : value === 'invalid' ? 'invalid' : value === 'unproven' ? 'unproven' : 'unchecked'
  return (
    <Badge tone={TONE[value ?? 'none']} testId="wa-tpl-validation">
      {t(`whatsapp.tpl.${key}`)}
    </Badge>
  )
}

/**
 * The templates the provider lists for this workspace, what each one's check came to, and which approved one each
 * project uses. A check asks the provider; a chip says verified only when the provider said so. A 403 hides the panel:
 * the server decides who may see it.
 */
export function WhatsappTemplatesPanel() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const provider = useQuery({ queryKey: ['wa-provider-templates'], queryFn: fetchProviderTemplates, retry: false })
  const local = useQuery({ queryKey: ['message-templates', 'all'], queryFn: () => fetchMessageTemplates(true) })
  const projects = useQuery(projectListQuery)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['wa-provider-templates'] })
    void queryClient.invalidateQueries({ queryKey: ['message-templates'] })
    void queryClient.invalidateQueries({ queryKey: ['whatsapp-settings'] })
  }

  const check = useMutation({
    mutationFn: (id: string) => validateTemplate(id),
    onSuccess: refresh,
    onError: (e) => toast(translateError(e), 'error'),
  })

  const choose = useMutation({
    mutationFn: async ({ projectId, from, to }: { projectId: string; from: string | null; to: string }) => {
      if (from && from !== to) await updateMessageTemplate(from, { project_id: null })
      if (to) await updateMessageTemplate(to, { project_id: projectId })
    },
    onSuccess: () => { refresh(); toast(t('whatsapp.tpl.chosen'), 'success') },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (provider.error instanceof ApiError && provider.error.status === 403) return <NoAccessNote what={t('whatsapp.tpl.title')} testId="wa-templates-no-access" />
  if (provider.isLoading) return <Skeleton className="h-24" />
  if (provider.isError) return <LoadFailedStrip testId="wa-tpl-failed" message={t('whatsapp.tpl.loadFailed')} onRetry={() => void provider.refetch()} />

  const list: ProviderTemplate[] = provider.data?.templates ?? []
  const usable = (local.data?.templates ?? []).filter((m) => m.meta_template_name && m.approval_status === 'approved' && m.is_active)
  const projectRows = projects.data ?? []

  return (
    <section className="min-w-0 space-y-3 rounded-[var(--radius-card)] border border-[var(--color-line)] p-3" data-testid="wa-templates">
      <header className="flex min-w-0 items-center gap-2">
        <ShieldCheck className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
        <h3 className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium">{t('whatsapp.tpl.title')}</h3>
        <Button variant="ghost" size="sm" onClick={() => void provider.refetch()} loading={provider.isFetching} aria-label={t('whatsapp.tpl.refresh')} data-testid="wa-tpl-refresh">
          <RefreshCw className="size-4" />
        </Button>
      </header>

      {provider.data && !provider.data.ok && provider.data.detail && (
        <p className="notice notice-warning" data-testid="wa-tpl-detail">{provider.data.detail}</p>
      )}

      {list.length === 0 ? (
        <p className="text-sm text-[var(--color-ink-muted)]" data-testid="wa-tpl-empty">{t('whatsapp.tpl.empty')}</p>
      ) : (
        <ul className="space-y-2">
          {list.map((tpl) => (
            <li key={`${tpl.name}|${tpl.language ?? ''}`} className="flex min-w-0 flex-wrap items-center gap-2" data-testid="wa-tpl-row">
              <span className="min-w-0 flex-1 basis-40 truncate font-medium" title={tpl.name} dir="ltr">{tpl.name}</span>
              {tpl.language && <Badge tone="neutral">{tpl.language}</Badge>}
              {tpl.status && <Badge tone="neutral" testId="wa-tpl-provider-status">{t('whatsapp.tpl.providerStatus', { status: tpl.status })}</Badge>}
              {tpl.message_uuid ? (
                <>
                  <ValidationChip value={tpl.validation} />
                  <Button
                    size="sm"
                    variant="secondary"
                    onClick={() => check.mutate(tpl.message_uuid as string)}
                    loading={check.isPending && check.variables === tpl.message_uuid}
                    data-testid="wa-tpl-check"
                  >
                    {t('whatsapp.tpl.check')}
                  </Button>
                </>
              ) : (
                <Badge tone="neutral" testId="wa-tpl-unregistered">{t('whatsapp.tpl.notRegistered')}</Badge>
              )}
            </li>
          ))}
        </ul>
      )}

      <div className="space-y-2 border-t border-[var(--color-line)] pt-3" data-testid="wa-tpl-projects">
        <p className="text-[0.875rem] font-medium">{t('whatsapp.tpl.perProject')}</p>
        {projectRows.length === 0 ? (
          <p className="text-sm text-[var(--color-ink-muted)]">{t('whatsapp.tpl.noProjects')}</p>
        ) : usable.length === 0 ? (
          <p className="text-sm text-[var(--color-ink-muted)]" data-testid="wa-tpl-no-approved">{t('whatsapp.tpl.noApproved')}</p>
        ) : (
          projectRows.map((p) => {
            const current = usable.find((m) => m.project_id === p.id)?.id ?? ''
            return (
              <div key={p.id} className="min-w-0" data-testid="wa-tpl-project">
                <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={p.name}>{p.name}</p>
                <OptionChips
                  label={p.name}
                  testId={`wa-tpl-pick-${p.id}`}
                  value={current}
                  options={[{ key: '', label: t('whatsapp.tpl.none') }, ...usable.map((m) => ({ key: m.id, label: m.name }))]}
                  onChange={(to) => { if (to !== current) choose.mutate({ projectId: p.id, from: current || null, to }) }}
                />
              </div>
            )
          })
        )}
      </div>
    </section>
  )
}
