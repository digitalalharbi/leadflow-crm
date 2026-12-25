import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { History, Rocket, RotateCcw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Button, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { fetchFormVersions, restoreFormVersion, type LandingForm } from '@/features/hub'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/**
 * Every publish is a version, kept for good. Restoring puts one back as the DRAFT in two presses: nothing a visitor sees changes until it is
 * published again, and the live version is never touched.
 */
export function VersionsPanel({ formId, canEdit, onRestored }: { formId: string; canEdit: boolean; onRestored: (form: LandingForm, version: number) => void }) {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [asking, setAsking] = useState<string | null>(null)
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['landing-form-versions', formId], queryFn: () => fetchFormVersions(formId) })

  const restore = useMutation({
    mutationFn: (v: { id: string; version: number }) => restoreFormVersion(formId, v.id).then((form) => ({ form, version: v.version })),
    onSuccess: ({ form, version }) => { setAsking(null); toast(t('hub.versions.restored', { n: version }), 'success'); onRestored(form, version) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <Skeleton className="h-40" />
  if (isError) return <ErrorState onRetry={() => void refetch()} />
  if (!data || data.length === 0) return <EmptyState title={t('hub.versions.empty')} />

  return (
    <BoardGrid as="ul" fill min="14rem" testId="versions-panel">
      {data.map((v) => (
        <BoardCard
          key={v.id}
          as="li"
          testId={`version-${v.version}`}
          tone={v.is_live ? 'brand' : 'neutral'}
          icon={History}
          title={`${t('hub.builder.version', { n: v.version })}${v.variant && v.variant !== 'A' ? ` · ${v.variant}` : ''}`}
          subtitle={`${new Date(v.published_at).toLocaleString(i18n.language, { dateStyle: 'medium', timeStyle: 'short' })}${v.published_by ? ` · ${v.published_by}` : ''} · ${t('hub.versions.leads', { n: v.submissions })}`}
          badge={v.is_live ? <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--brand-soft)] px-2 py-0.5 text-[0.75rem] font-bold text-[var(--brand-text)]"><Rocket className="size-3" aria-hidden />{t('hub.versions.live')}</span> : undefined}
          foot={canEdit ? (
            asking === v.id
              ? <Button size="sm" variant="danger" loading={restore.isPending} icon={<RotateCcw className="size-4" />} onClick={() => restore.mutate({ id: v.id, version: v.version })} data-testid={`version-confirm-${v.version}`}>{t('hub.versions.confirm')}</Button>
              : <Button size="sm" variant="ghost" icon={<RotateCcw className="size-4" />} onClick={() => setAsking(v.id)} data-testid={`version-restore-${v.version}`}>{t('hub.versions.restore')}</Button>
          ) : undefined}
        />
      ))}
    </BoardGrid>
  )
}
