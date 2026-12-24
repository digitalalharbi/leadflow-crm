import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, ShieldCheck, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input, Skeleton } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { approveHost, fetchApprovedHosts, removeApprovedHost } from '@/features/tracking'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/** The web hosts the workspace's links may open. Removing one stops its links at once, so the chip says what it does. */
export function ApprovedHostsPanel({ canEdit }: { canEdit: boolean }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [host, setHost] = useState('')
  const { data, isLoading } = useQuery({ queryKey: ['tracking-approved-hosts'], queryFn: fetchApprovedHosts })
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['tracking-approved-hosts'] })
  const add = useMutation({ mutationFn: () => approveHost(host.trim()), onSuccess: () => { setHost(''); refresh() }, onError: (e) => toast(translateError(e), 'error') })
  const remove = useMutation({ mutationFn: (id: number) => removeApprovedHost(id), onSuccess: refresh, onError: (e) => toast(translateError(e), 'error') })

  return (
    <section className="rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="approved-hosts">
      <h3 className="mb-2 flex items-center gap-1.5 font-extrabold"><ShieldCheck className="size-4" aria-hidden />{t('linkCentre.host.title')}<Hint text={t('linkCentre.host.tip')} /></h3>
      {isLoading ? <Skeleton className="h-8" /> : (
        <ul className="flex flex-wrap gap-1.5">
          {(data?.hosts ?? []).length === 0 && <li className="t-caption text-[var(--color-ink-subtle)]">{t('linkCentre.host.empty')}</li>}
          {data?.hosts.map((h) => (
            <li key={h.id} className="inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--color-surface-muted)] ps-3 pe-1 text-[0.875rem] font-semibold" data-testid={`host-${h.host}`}>
              <span className="min-w-0 truncate" dir="ltr" title={h.host}>{h.host}</span>
              {canEdit && <button type="button" data-testid={`host-remove-${h.host}`} aria-label={t('linkCentre.host.remove')} title={t('linkCentre.host.remove')} onClick={() => remove.mutate(h.id)} className="pressable grid size-6 place-items-center rounded-full"><X className="size-3.5" aria-hidden /></button>}
            </li>
          ))}
        </ul>
      )}
      {canEdit && (
        <form className="mt-2 flex items-start gap-2" onSubmit={(e) => { e.preventDefault(); if (host.trim()) add.mutate() }}>
          <Input aria-label={t('linkCentre.host.title')} dir="ltr" containerClassName="flex-1" placeholder={t('linkCentre.host.placeholder')} value={host} onChange={(e) => setHost(e.target.value)} data-testid="host-input" />
          <Button type="submit" size="sm" icon={<Plus className="size-4" />} loading={add.isPending} disabled={!host.trim()} data-testid="host-add">{t('linkCentre.host.add')}</Button>
        </form>
      )}
    </section>
  )
}
