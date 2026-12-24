import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Inbox, Link2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { ConnectFormDialog } from '@/components/projects/ConnectFormDialog'
import { Button, Card, CardBody, CardHeader, ErrorState, Input, Modal, Skeleton } from '@/components/ui'
import { projectListQuery } from '@/features/leads'
import { unmappedFormsQuery, type UnmappedForm } from '@/features/leadSources'
import { useApiError } from '@/hooks/useApiError'
import { formatLastSeen, formatNumber } from '@/lib/format'
import { can, useAuth } from '@/stores/auth'

/**
 * The queue of forms whose leads arrived and that nobody has tied to a project. Nothing here is cleared by waiting: a card leaves only
 * when its form is tied, and its earlier leads can move to the project in the same step.
 */
export function UnmappedFormsBoard() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const translateError = useApiError()
  const canEdit = can.has(user, 'tracking.edit')
  const { data, isLoading, isError, error, refetch } = useQuery(unmappedFormsQuery)
  const [picking, setPicking] = useState<UnmappedForm | null>(null)
  const [target, setTarget] = useState<{ form: UnmappedForm; projectId: string } | null>(null)

  if (isLoading) return <Skeleton className="h-24" />
  if (isError) return <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
  // A workspace with nothing waiting shows nothing: an empty queue is not a card.
  if (!data || data.total === 0) return null

  return (
    <Card data-testid="unmapped-forms">
      <CardHeader title={t('hub.unmapped.title')} description={t('hub.unmapped.count', { forms: formatNumber(data.total), leads: formatNumber(data.leads) })} />
      <CardBody>
        <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          {data.forms.map((f) => (
            <li key={`${f.provider}-${f.form_ref}`} className="min-w-0 rounded-xl border border-[var(--color-line)] p-3" data-testid="unmapped-form" data-form={f.form_ref}>
              <div className="flex min-w-0 items-start gap-2">
                <ProviderMark provider={f.provider} />
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold" title={f.form_name ?? f.form_ref}>{f.form_name ?? f.form_ref}</p>
                  <p className="t-caption tabular truncate" dir="ltr" title={f.form_ref}>{f.form_ref}</p>
                </div>
              </div>
              <dl className="mt-2 grid grid-cols-2 gap-1 text-center">
                <div><dd className="tabular text-[1.0625rem] font-bold">{formatNumber(f.leads)}</dd><dt className="t-caption">{t('hub.unmapped.leads')}</dt></div>
                <div><dd className="tabular text-[1.0625rem] font-bold">{formatNumber(f.leads_without_project)}</dd><dt className="t-caption">{t('hub.unmapped.noProject')}</dt></div>
              </dl>
              <p className="t-caption mt-1">{f.last_seen_at ? formatLastSeen(f.last_seen_at, i18n.language) : '—'}</p>
              {canEdit && <Button size="sm" className="mt-2 w-full" icon={<Link2 className="size-4" />} onClick={() => setPicking(f)} data-testid="unmapped-connect">{t('hub.unmapped.connect')}</Button>}
            </li>
          ))}
        </ul>
      </CardBody>
      {picking && <ProjectPicker form={picking} onClose={() => setPicking(null)} onPick={(projectId) => { setTarget({ form: picking, projectId }); setPicking(null) }} />}
      {target && <ConnectFormDialog projectId={target.projectId} initial={{ provider: target.form.provider, form_ref: target.form.form_ref, form_name: target.form.form_name }} onClose={() => setTarget(null)} />}
    </Card>
  )
}

function ProjectPicker({ form, onClose, onPick }: { form: UnmappedForm; onClose: () => void; onPick: (projectId: string) => void }) {
  const { t } = useTranslation()
  const [q, setQ] = useState('')
  const { data, isLoading } = useQuery(projectListQuery)
  const shown = useMemo(() => (data ?? []).filter((p) => p.name.toLowerCase().includes(q.trim().toLowerCase())).slice(0, 12), [data, q])

  return (
    <Modal open onClose={onClose} title={t('hub.unmapped.pick')} description={form.form_name ?? form.form_ref}>
      <div className="space-y-3" data-testid="unmapped-project-picker">
        {(data?.length ?? 0) > 8 && <Input aria-label={t('common.search')} placeholder={t('common.search')} value={q} onChange={(e) => setQ(e.target.value)} />}
        {isLoading && <Skeleton className="h-12" />}
        {!isLoading && shown.length === 0 && <p className="t-caption flex items-center gap-1.5"><Inbox className="size-4" aria-hidden />{t('hub.unmapped.noProjects')}</p>}
        <OptionChips label={t('hub.unmapped.pick')} value="" onChange={onPick} options={shown.map((p) => ({ key: p.id, label: p.name }))} testId="unmapped-project" />
      </div>
    </Modal>
  )
}
