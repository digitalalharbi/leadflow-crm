import { FormsCompare } from './FormsCompare'
import { FormAnswersPanel } from './FormAnswersPanel'
import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, ExternalLink, Eye, FilePlus2, Link2, Pencil, Users2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, CompactList, CompactRow, DetailSheet, EmptyState, ErrorState, MetricPill, Skeleton } from '@/components/ui'
import { FormThumb } from '@/components/forms/FormThumb'
import { NewFormDialog } from '@/components/forms/builder/NewFormDialog'
import { JourneyBoard } from '@/components/forms/builder/JourneyBoard'
import { FormAftercare } from './FormAftercare'
import { duplicateForm, fetchForms } from '@/features/hub'
import { useApiError } from '@/hooks/useApiError'
import { askedFields, FORM_TONE, formState, type FormState } from '@/lib/formState'
import { useUi } from '@/stores/ui'
import { Hint } from '@/components/boards/Hint'

const iconBtn = 'pressable grid size-8 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'

/**
 * The workspace's pages as one board: each a card with the page drawn as a small phone, what state it is in (live, edits not
 * published, draft) and the one thing to do about it, with the actions at the foot. State chips narrow the list; the
 * journey board under it is the funnel of the same pages.
 */
export function FormsPanel({ canEdit }: { canEdit: boolean }) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [creating, setCreating] = useState(false)
  const [filter, setFilter] = useState<'' | FormState>('')
  const [detail, setDetail] = useState<string | null>(null)
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['landing-forms'], queryFn: fetchForms })
  const copyLink = async (path: string) => {
    const url = `${window.location.origin}${path}`
    try { await navigator.clipboard.writeText(url); toast(t('tracking.copied'), 'success') } catch { toast(url, 'info') }
  }

  const copy = useMutation({
    mutationFn: (id: string) => duplicateForm(id),
    onSuccess: ({ form }) => { void queryClient.invalidateQueries({ queryKey: ['landing-forms'] }); navigate(`/tracking/forms/${form.id}`) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const forms = useMemo(() => data ?? [], [data])
  const counts = useMemo(() => forms.reduce<Record<string, number>>((acc, f) => ({ ...acc, [formState(f)]: (acc[formState(f)] ?? 0) + 1 }), {}), [forms])
  const shown = forms.filter((f) => filter === '' || formState(f) === filter)

  return (
    <div className="space-y-3" data-testid="forms-panel">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex min-w-0 items-center gap-2">
          <OptionChips label={t('hub.forms.statusLabel')} testId="forms-state" value={filter} onChange={(k) => setFilter(k as '' | FormState)}
            options={[{ key: '', label: `${t('common.all')} · ${forms.length}` }, ...(['live', 'unpublished', 'draft'] as const).filter((s) => counts[s]).map((s) => ({ key: s, label: `${t(`hub.forms.state.${s}`)} · ${counts[s]}` }))]} />
          <Hint text={t('hub.forms.intro')} />
        </div>
        {canEdit && <Button icon={<FilePlus2 className="size-4" />} onClick={() => setCreating(true)} data-testid="new-form">{t('hub.forms.new')}</Button>}
      </div>
      {isLoading ? <Skeleton className="h-40" /> : isError ? <ErrorState onRetry={() => void refetch()} /> : forms.length === 0 ? (
        <EmptyState title={t('hub.forms.emptyTitle')} body={t('hub.forms.emptyBody')} next={canEdit ? { label: t('hub.forms.new'), onClick: () => setCreating(true), testId: 'new-form-empty' } : undefined} />
      ) : (
        <>
        <FormsCompare />
        <CompactList testId="form-list">
          {shown.map((f) => {
            const state = formState(f)
            const live = f.status === 'published' && f.public_path
            const stateWord = state === 'live' && f.published_version ? t('hub.builder.liveVersion', { n: f.published_version.version }) : t(`hub.forms.state.${state}`)

            return (
              <CompactRow
                key={f.id}
                className="max-sm:flex-wrap"
                testId={`form-${f.id}`}
                title={f.name}
                subtitle={f.project?.name ?? t(`hub.forms.next.${state}`)}
                tone={FORM_TONE[state]}
                mark={`${stateWord} — ${t(`hub.forms.next.${state}`)}`}
                onOpen={() => setDetail(f.id)}
                action={(
                  <span className="flex shrink-0 items-center gap-1">
                    <button type="button" className={iconBtn} onClick={() => navigate(`/tracking/forms/${f.id}`)} title={t('hub.forms.edit')} aria-label={t('hub.forms.edit')} data-testid={`open-form-${f.id}`}><Pencil className="size-4" aria-hidden /></button>
                    <button type="button" className={iconBtn} onClick={() => navigate(`/tracking/forms/${f.id}?pane=preview`)} title={t('share.preview')} aria-label={t('share.preview')} data-testid={`preview-form-${f.id}`}><Eye className="size-4" aria-hidden /></button>
                    {live && <button type="button" className={iconBtn} onClick={() => void copyLink(f.public_path as string)} title={t('hub.forms.copyLink')} aria-label={t('hub.forms.copyLink')} data-testid={`copy-form-link-${f.id}`}><Link2 className="size-4" aria-hidden /></button>}
                    {live && <a href={f.public_path as string} target="_blank" rel="noopener noreferrer" className={iconBtn} title={t('hub.forms.viewLive')} aria-label={t('hub.forms.viewLive')} data-testid={`view-form-${f.id}`}><ExternalLink className="size-4" aria-hidden /></a>}
                    {canEdit && <button type="button" className={iconBtn} disabled={copy.isPending && copy.variables === f.id} onClick={() => copy.mutate(f.id)} title={t('hub.builder.duplicateForm')} aria-label={t('hub.builder.duplicateForm')} data-testid={`duplicate-form-${f.id}`}><Copy className="size-4" aria-hidden /></button>}
                  </span>
                )}
              >
                <span className="flex min-w-0 flex-wrap items-center gap-1">
                  <span className="w-7 shrink-0"><FormThumb form={f} compact /></span>
                  <span data-testid={`form-status-${f.id}`} data-state={state} className="sr-only">{stateWord}</span>
                  <MetricPill label={t('hub.forms.questions')} value={askedFields(f).length} />
                  <MetricPill icon={Link2} label={t('hub.forms.links')} value={f.links_count ?? 0} />
                  {f.leads_count != null && <span className="inline-flex items-center gap-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" data-testid={`form-leads-${f.id}`}><Users2 className="size-3.5" aria-hidden />{t('hub.forms.leadCount', { n: f.leads_count })}</span>}
                </span>
              </CompactRow>
            )
          })}
        </CompactList>
        </>
      )}
      {forms.length > 0 && <JourneyBoard groups={['page', 'campaign', 'source', 'device', 'day']} />}
      {(() => {
        const f = forms.find((x) => x.id === detail)
        if (!f) return null
        const state = formState(f)

        return (
          <DetailSheet open onClose={() => setDetail(null)} title={f.name} subtitle={f.project?.name} testId={`form-detail-${f.id}`}
            actions={<Button onClick={() => navigate(`/tracking/forms/${f.id}`)} data-testid={`form-detail-edit-${f.id}`}>{t('hub.forms.edit')}</Button>}>
            <dl className="space-y-3 text-sm">
              <div><dt className="t-caption">{t('tracking.status')}</dt><dd className="font-semibold">{t(`hub.forms.state.${state}`)} — {t(`hub.forms.next.${state}`)}</dd></div>
              <div><dt className="t-caption">{t('hub.forms.questions')}</dt><dd><b dir="ltr">{askedFields(f).length}</b> — {t('hub.forms.def.questions')}</dd></div>
              <div><dt className="t-caption">{t('hub.forms.links')}</dt><dd><b dir="ltr">{f.links_count ?? '—'}</b> — {t('hub.forms.def.links')}</dd></div>
              <div><dt className="t-caption">{t('tracking.stat.leads')}</dt><dd><b dir="ltr">{f.leads_count ?? '—'}</b> — {t('hub.forms.def.leads')}</dd></div>
            </dl>
            <div className="mt-3"><FormAftercare formId={f.id} /></div>
            <h3 className="t-card-title mt-4 mb-2">{t('hub.answers.title')}</h3>
            <FormAnswersPanel formId={f.id} />
          </DetailSheet>
        )
      })()}
      <NewFormDialog open={creating} onClose={() => setCreating(false)} onCreated={(id) => { setCreating(false); void queryClient.invalidateQueries({ queryKey: ['landing-forms'] }); navigate(`/tracking/forms/${id}`) }} />
    </div>
  )
}
