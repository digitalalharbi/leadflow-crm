import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, FilePlus2, Lock } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { CopyButton } from '@/components/integrations/SourceCard'
import { fetchLeadForms, fetchSnapchatForms, registerSnapchatForm, type SnapchatFormRow } from '@/features/adConnections'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'

type FormTone = 'waiting' | 'ok' | 'error'

/** Delivering once a lead arrived, failing when deliveries came and none was taken, waiting before the first. */
export function formTone(row: SnapchatFormRow): FormTone {
  if ((row.received ?? 0) > 0) return 'ok'
  if (row.failed > 0) return 'error'

  return 'waiting'
}

const DOT: Record<FormTone, string> = { waiting: 'bg-[var(--color-warning)]', ok: 'bg-[var(--color-success)]', error: 'bg-[var(--color-danger)]' }

/**
 * Snapchat sends a form's answers to a web address, signed with a secret it makes when the form is registered.
 * Pick the form, register it, copy the address; the secret is on screen once, and only until it is dismissed.
 */
export function SnapchatForms() {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [picked, setPicked] = useState('')
  // In memory only: never a query, never storage. Closing the drawer unmounts this and drops it.
  const [fresh, setFresh] = useState<{ formId: string; secret: string } | null>(null)

  const forms = useQuery({ queryKey: ['snapchat-lead-forms'], queryFn: () => fetchLeadForms('snapchat'), retry: false })
  const registered = useQuery({ queryKey: ['snapchat-form-webhook'], queryFn: fetchSnapchatForms, retry: false, refetchInterval: 60_000 })

  const register = useMutation({
    mutationFn: (formId: string) => registerSnapchatForm(formId),
    onSuccess: (result) => {
      setFresh({ formId: result.form_id, secret: result.secret })
      setPicked('')
      void queryClient.invalidateQueries({ queryKey: ['snapchat-form-webhook'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (forms.isLoading || registered.isLoading) return <Skeleton className="h-24" />

  const known = new Map((forms.data?.forms ?? []).map((f) => [f.external_id, f.name]))
  const rows = registered.data?.forms ?? []
  const done = new Set(rows.map((r) => r.form_id))
  const options = (forms.data?.forms ?? []).map((f) => ({ key: f.external_id, label: done.has(f.external_id) ? `✓ ${f.name}` : f.name }))
  const url = registered.data?.webhook_url ?? null

  return (
    <div className="space-y-2.5" data-testid="snap-forms">
      <p className="t-label flex items-center gap-1.5">
        <FilePlus2 className="size-4 text-[var(--brand)]" aria-hidden />
        {t('adConnections.snapForms.title')}
      </p>

      {options.length > 0 ? (
        <OptionChips label={t('adConnections.snapForms.title')} options={options} value={picked} onChange={setPicked} testId="snap-form-pick" />
      ) : (
        <p className="t-caption" title={t('adConnections.snapForms.noneHint')} data-testid="snap-forms-none">{t('adConnections.snapForms.none')}</p>
      )}

      {picked && (
        <Button size="sm" icon={<FilePlus2 className="size-4" />} loading={register.isPending} onClick={() => register.mutate(picked)} data-testid="snap-form-register">
          {done.has(picked) ? t('adConnections.snapForms.again') : t('adConnections.snapForms.register')}
        </Button>
      )}

      {fresh && (
        <div className="space-y-1.5 rounded-[var(--radius-control)] border border-[var(--color-warning)]/50 bg-[var(--color-surface-muted)] p-2.5" data-testid="snap-form-secret">
          <p className="flex items-center gap-1.5 text-[0.8125rem] font-medium" title={t('adConnections.snapForms.onceHint')}>
            <Lock className="size-3.5 text-[var(--color-warning)]" aria-hidden />
            {t('adConnections.snapForms.secret')}
          </p>
          <div className="flex items-center gap-1.5">
            <code className="min-w-0 flex-1 truncate text-[0.8125rem]" dir="ltr">{fresh.secret}</code>
            <CopyButton value={fresh.secret} />
          </div>
          <Button size="sm" variant="outline" icon={<Check className="size-4" />} onClick={() => setFresh(null)} data-testid="snap-form-secret-done">
            {t('adConnections.snapForms.done')}
          </Button>
        </div>
      )}

      {url && (
        <div className="flex items-center gap-1.5 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2" data-testid="snap-form-url">
          <code className="min-w-0 flex-1 truncate text-[0.8125rem]" dir="ltr" title={url}>{url}</code>
          <CopyButton value={url} />
        </div>
      )}

      {rows.length > 0 && (
        <ul className="flex flex-wrap gap-1" data-testid="snap-form-status">
          {rows.map((row) => {
            const tone = formTone(row)
            const detail = [
              t(`adConnections.snapForms.state.${tone}`),
              row.last_delivery_at ? t('adConnections.flow.lastLead', { when: formatRelative(row.last_delivery_at, i18n.language) }) : null,
              row.received !== null ? t('adConnections.flow.count', { count: row.received }) : null,
              row.failed > 0 ? t('adConnections.snapForms.failed', { count: row.failed }) : null,
            ].filter(Boolean).join('\n')

            return (
              <li key={row.form_id} title={detail} data-tone={tone} data-testid={`snap-form-${row.form_id}`}
                className="inline-flex max-w-full items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem]">
                <span className={cn('size-2 shrink-0 rounded-full', DOT[tone])} aria-hidden />
                <span className="truncate">{known.get(row.form_id) ?? row.form_id}</span>
                <span className="tabular text-[var(--color-ink-subtle)]" dir="ltr">{row.received ?? '—'}</span>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}
