import { useEffect, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, FlaskConical, Info, Lock, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Badge, Button, ErrorState, Input, Modal, Skeleton } from '@/components/ui'
import { createLeadFormMapping, fetchPlatformForms, LEAD_FORM_PROVIDERS, MAPPING_TARGETS, previewFormMapping, type MappingPreview, type PlatformFormRow } from '@/features/leadSources'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { formatLastSeen } from '@/lib/format'
import { useUi } from '@/stores/ui'

const SKIP = ''

/**
 * Tie a platform's form to this project: choose the platform, then the form (from what the approved account lists and what has already
 * arrived, or by its id), say which answer is which, try it on a sample, and switch it on. Nothing is saved until the last step, and
 * the sample test writes nothing.
 */
export function ConnectFormDialog({ projectId, onClose, initial, embedded = false, lockProvider = false }: { projectId: string; onClose: () => void; initial?: { provider: string; form_ref: string; form_name?: string | null }; /** Drawn in place (a step of a wizard) instead of in a dialog of its own. */ embedded?: boolean; lockProvider?: boolean }) {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [provider, setProvider] = useState<string>(initial?.provider ?? 'meta')
  const [formRef, setFormRef] = useState(initial?.form_ref ?? '')
  const [formName, setFormName] = useState(initial?.form_name ?? '')
  const [map, setMap] = useState<Record<string, string>>({})
  const [sample, setSample] = useState<Record<string, string>>({})
  const [extra, setExtra] = useState('')
  const [adopt, setAdopt] = useState(true)
  const [seeded, setSeeded] = useState('')

  const forms = useQuery({ queryKey: ['platform-forms', projectId, provider], queryFn: () => fetchPlatformForms(projectId, provider), retry: false })
  const chosen: PlatformFormRow | undefined = forms.data?.forms?.find((f) => f.form_ref === formRef.trim())

  const [result, setResult] = useState<MappingPreview | null>(null)
  const seedKey = `${provider}|${formRef.trim()}`

  // The questions of leads already received through this form, read once per form: the starting point for the mapping.
  const seed = useQuery({
    queryKey: ['form-seed', projectId, seedKey],
    queryFn: () => previewFormMapping(projectId, { provider, form_ref: formRef.trim(), field_mapping: {} }),
    enabled: formRef.trim() !== '',
    retry: false,
  })

  useEffect(() => {
    if (seed.data && seeded !== seedKey) {
      setMap(seed.data.suggested_mapping)
      setSeeded(seedKey)
      setResult(null)
    }
  }, [seed.data, seeded, seedKey])

  const questions = useMemo(() => {
    const list = [...(seed.data?.unmapped_questions ?? []), ...(seed.data?.mapped.map((m) => m.question) ?? []), ...Object.keys(map)]

    return Array.from(new Set(list))
  }, [seed.data, map])

  const test = useMutation({
    mutationFn: () => previewFormMapping(projectId, { provider, form_ref: formRef.trim(), field_mapping: map, sample: Object.fromEntries(Object.entries(sample).filter(([, v]) => v.trim() !== '')) }),
    onSuccess: setResult,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const save = useMutation({
    mutationFn: () => createLeadFormMapping(projectId, { provider, form_ref: formRef.trim(), form_name: formName.trim() || chosen?.form_name || null, field_mapping: map, adopt_existing: adopt && (chosen?.leads_without_project ?? 0) > 0 }),
    onSuccess: (r) => {
      void queryClient.invalidateQueries({ queryKey: ['lead-sources', projectId] })
      void queryClient.invalidateQueries({ queryKey: ['unmapped-forms'] })
      toast(r.adopted > 0 ? t('hub.sources.connect.savedAdopted', { n: r.adopted }) : t('hub.sources.platformSaved'), 'success')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const blocked = chosen?.state === 'mapped_elsewhere' || chosen?.state === 'mapped_here'
  const targetOptions = [{ key: SKIP, label: t('hub.sources.connect.skip') }, ...MAPPING_TARGETS.map((k) => ({ key: k, label: t(`hub.sources.targets.${k}`) }))]
  const setTarget = (question: string, target: string) => setMap((m) => {
    const next = { ...m }
    if (target === SKIP) delete next[question]
    else next[question] = target

    return next
  })
  const withIdentity = Object.values(map).some((v) => v === 'phone' || v === 'email')

  const footer = <><Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button><Button loading={save.isPending} disabled={!formRef.trim() || blocked || !withIdentity} onClick={() => save.mutate()} data-testid="platform-activate">{t('hub.sources.activate')}</Button></>

  const content = (
      <div className="space-y-4" data-testid="connect-form">
        {!lockProvider && <OptionChips label={t('hub.sources.platform')} testId="platform-provider" value={provider} onChange={(p) => { setProvider(p); setFormRef(''); setFormName(''); setMap({}); setResult(null) }}
          options={LEAD_FORM_PROVIDERS.map((p) => ({ key: p, label: t(`hub.sources.providers.${p}`) }))} />}

        <section className="space-y-2" aria-label={t('hub.sources.connect.pickForm')}>
          <p className="t-label flex items-center gap-1.5">{t('hub.sources.connect.pickForm')}
            {forms.data && !forms.data.supported && <span title={t('hub.sources.connect.noList')}><Info className="size-4 text-[var(--color-ink-subtle)]" aria-label={t('hub.sources.connect.noList')} /></span>}
            {forms.data?.error === 'not_connected' && <span title={t('hub.sources.connect.notConnected')}><Lock className="size-4 text-[var(--color-ink-subtle)]" aria-label={t('hub.sources.connect.notConnected')} /></span>}
            {forms.data?.error === 'platform_refused' && <span title={t('hub.sources.connect.refused')}><AlertTriangle className="size-4 text-[var(--color-warning)]" aria-label={t('hub.sources.connect.refused')} /></span>}
          </p>
          {forms.isLoading && <Skeleton className="h-16" />}
          {forms.isError && <ErrorState message={translateError(forms.error)} onRetry={() => void forms.refetch()} />}
          {(forms.data?.forms?.length ?? 0) > 0 && (
            <ul className="grid max-h-48 gap-1.5 overflow-y-auto sm:grid-cols-2" data-testid="form-choices">
              {forms.data!.forms.map((f) => (
                <li key={f.form_ref} className="min-w-0">
                  <button type="button" onClick={() => { setFormRef(f.form_ref); setFormName(f.form_name ?? ''); setMap({}); setResult(null) }} aria-pressed={formRef === f.form_ref} data-testid={`form-choice-${f.form_ref}`}
                    className={cn('pressable flex w-full min-w-0 flex-col items-start gap-0.5 rounded-xl border p-2 text-start', formRef === f.form_ref ? 'border-[var(--brand)] bg-[var(--brand-soft)]' : 'border-[var(--color-line)]')}>
                    <span className="w-full truncate font-medium" title={f.form_name ?? f.form_ref}>{f.form_name ?? f.form_ref}</span>
                    <span className="flex w-full min-w-0 items-center gap-1.5">
                      <Badge tone={f.state === 'unmapped' ? 'warning' : 'neutral'}>{t(`hub.sources.connect.state.${f.state}`)}</Badge>
                      <span className="t-caption tabular truncate">{t('hub.sources.connect.leadsCount', { n: f.leads })}{f.last_seen_at ? ` · ${formatLastSeen(f.last_seen_at, i18n.language)}` : ''}</span>
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}
          <Input label={t('hub.sources.formId')} dir="ltr" value={formRef} onChange={(e) => { setFormRef(e.target.value); setMap({}); setResult(null) }} data-testid="platform-form-id" />
          <Input label={t('hub.forms.name')} value={formName} onChange={(e) => setFormName(e.target.value)} data-testid="platform-form-name" />
          {blocked && <p className="t-caption flex items-center gap-1.5 text-[var(--color-warning)]" data-testid="form-taken"><AlertTriangle className="size-4" aria-hidden />{t(`hub.sources.connect.taken.${chosen!.state}`)}</p>}
        </section>

        {formRef.trim() !== '' && !blocked && (
          <section className="space-y-2" aria-label={t('hub.sources.mapFields')} data-testid="connect-mapping">
            <p className="t-label">{t('hub.sources.mapFields')}</p>
            {seed.isLoading && <Skeleton className="h-12" />}
            {questions.length === 0 && !seed.isLoading && <p className="t-caption">{t('hub.sources.connect.noQuestions')}</p>}
            {questions.map((q) => (
              <div key={q} className="min-w-0 space-y-1 rounded-xl border border-[var(--color-line)] p-2" data-testid="map-row">
                <div className="flex min-w-0 items-center gap-2">
                  <span className="min-w-0 flex-1 truncate font-medium" dir="auto" title={q}>{q}</span>
                  <Input aria-label={t('hub.sources.connect.sample')} placeholder={t('hub.sources.connect.sample')} className="w-32 shrink-0" value={sample[q] ?? ''} onChange={(e) => setSample({ ...sample, [q]: e.target.value })} data-testid="map-sample" />
                </div>
                <OptionChips label={q} value={map[q] ?? SKIP} onChange={(k) => setTarget(q, k)} options={targetOptions} testId="map-target" />
              </div>
            ))}
            <div className="flex items-end gap-2">
              <Input label={t('hub.sources.platformField')} dir="ltr" value={extra} onChange={(e) => setExtra(e.target.value)} className="min-w-0 flex-1" data-testid="map-new-question" />
              <Button size="sm" variant="ghost" icon={<Plus className="size-4" />} disabled={!extra.trim()} onClick={() => { setMap({ ...map, [extra.trim().toLowerCase()]: 'city' }); setExtra('') }}>{t('hub.sources.addField')}</Button>
            </div>

            {!withIdentity && <p className="t-caption flex items-center gap-1.5 text-[var(--color-danger)]" data-testid="no-identity"><AlertTriangle className="size-4" aria-hidden />{t('hub.sources.connect.needIdentity')}</p>}

            {(chosen?.leads_without_project ?? 0) > 0 && (
              <button type="button" aria-pressed={adopt} onClick={() => setAdopt(!adopt)} data-testid="adopt-existing"
                className={cn('pressable rounded-full px-3 py-1 text-[0.875rem] font-medium', adopt ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                {t('hub.sources.connect.adopt', { n: chosen!.leads_without_project })}
              </button>
            )}

            <Button size="sm" variant="secondary" icon={<FlaskConical className="size-4" />} loading={test.isPending} onClick={() => test.mutate()} data-testid="test-mapping">{t('hub.sources.connect.test')}</Button>
            {result && <PreviewResult result={result} />}
          </section>
        )}
      </div>
  )

  if (embedded) return <div className="space-y-3">{content}<div className="flex justify-end gap-2" data-testid="connect-form-foot">{footer}</div></div>

  return <Modal open onClose={onClose} title={t('hub.sources.types.platform_form')} footer={footer}>{content}</Modal>
}

function PreviewResult({ result }: { result: MappingPreview }) {
  const { t } = useTranslation()
  const ok = result.accepted === true

  return (
    <div className="space-y-1.5 rounded-xl bg-[var(--color-surface-muted)] p-2.5" data-testid="test-result" data-accepted={String(result.accepted)}>
      <div className="flex flex-wrap items-center gap-1.5">
        {result.accepted === null
          ? <Badge tone="neutral">{t('hub.sources.connect.nothingToTest')}</Badge>
          : <Badge tone={ok ? 'success' : 'danger'}>{ok ? <CheckCircle2 className="me-1 inline size-3.5" aria-hidden /> : <AlertTriangle className="me-1 inline size-3.5" aria-hidden />}{t(ok ? 'hub.sources.connect.wouldAccept' : `hub.sources.connect.reason.${result.reason ?? 'no_identity'}`)}</Badge>}
        {result.phone_normalised && <Badge tone="neutral"><span dir="ltr" className="tabular">{result.phone_normalised}</span></Badge>}
        {result.matches_existing && <Badge tone="warning">{t('hub.sources.connect.known')}</Badge>}
        {result.consent.question && !result.consent.mapped && <span title={t('hub.sources.connect.consentUnmapped', { q: result.consent.question })}><Badge tone="warning">{t('hub.sources.connect.consent')}</Badge></span>}
      </div>
    </div>
  )
}
