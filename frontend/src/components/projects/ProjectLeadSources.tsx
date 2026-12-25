import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FileSpreadsheet, Globe, Megaphone, MessageCircle, Phone, Plus, Upload, Webhook, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, BoardCard, BoardGrid, Button, Card, CardBody, CardHeader, EmptyState, ErrorState, Input, MetricPill, Modal, Skeleton } from '@/components/ui'
import { RankedRingBoard, type RankedRow } from '@/components/boards/RankedRingBoard'
import { brandRamp } from '@/components/visual'
import { OptionChips } from '@/components/boards/FilterChips'
import { createForm, uploadFormAsset, type PageTemplate } from '@/features/hub'
import { ConnectFormDialog } from '@/components/projects/ConnectFormDialog'
import { deleteLeadFormMapping, fetchLeadSources, updateLeadFormMapping, fetchPageComparison, setProjectLogo, type LeadSource, type SourceType } from '@/features/leadSources'
import { useApiError } from '@/hooks/useApiError'
import { formatLastSeen } from '@/lib/format'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

const ICON: Record<SourceType, LucideIcon> = { landing_page: Globe, platform_form: Megaphone, google_sheet: FileSpreadsheet, whatsapp: MessageCircle, call: Phone, api: Webhook, import: Upload }
const TONE = { connected: 'success', awaiting_setup: 'neutral', error: 'danger' } as const
const TEMPLATES: PageTemplate[] = ['real_estate_lead', 'project_showcase', 'service_offer', 'minimal_lead']
const ADD: Array<{ key: string; icon: LucideIcon }> = [
  { key: 'landing_page', icon: Globe }, { key: 'platform_form', icon: Megaphone }, { key: 'google_sheet', icon: FileSpreadsheet },
  { key: 'whatsapp', icon: MessageCircle }, { key: 'call', icon: Phone }, { key: 'api', icon: Webhook }, { key: 'import', icon: Upload },
]

/**
 * Project → Lead Sources: every way a lead reaches this project, on one list, whatever it is. A landing page, a platform's form and a
 * spreadsheet look alike here because they end alike: in the project's one pipeline.
 */
export function ProjectLeadSources({ projectId, projectName }: { projectId: string; projectName: string }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const canEdit = can.has(user, 'tracking.edit')
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [adding, setAdding] = useState(false)
  const [kind, setKind] = useState<'page' | 'platform' | null>(null)
  const { data, isLoading, isError, error, refetch } = useQuery({ queryKey: ['lead-sources', projectId], queryFn: () => fetchLeadSources(projectId) })
  const { data: compare } = useQuery({ queryKey: ['lead-sources-compare', projectId], queryFn: () => fetchPageComparison(projectId) })

  const logo = useMutation({
    mutationFn: async (file: File) => setProjectLogo(projectId, (await uploadFormAsset(file)).url),
    onSuccess: () => { toast(t('hub.sources.logoSaved'), 'success'); void queryClient.invalidateQueries({ queryKey: ['project', projectId] }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const mappingAct = useMutation({
    mutationFn: ({ id, active, remove }: { id: string; active?: boolean; remove?: boolean }) => (remove ? deleteLeadFormMapping(projectId, id) : updateLeadFormMapping(projectId, id, { is_active: active })),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['lead-sources', projectId] }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <Skeleton className="h-64" />
  if (isError || !data) return <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>

  const sourceLabel = (source: LeadSource) => (source.type === 'landing_page' || source.type === 'platform_form' || source.type === 'google_sheet' ? source.name : t(`hub.sources.types.${source.type}`))
  const ramp = brandRamp(Math.max(3, data.sources.length))

  const open = (source: LeadSource) => {
    if (source.type === 'landing_page') return `/tracking/forms/${source.id}`
    if (source.type === 'import') return `/integrations?import=1&project=${projectId}`
    if (source.type === 'google_sheet' || source.type === 'api') return `/integrations?project=${projectId}`

    return '/integrations'
  }

  return (
    <div className="space-y-4" data-testid="lead-sources">
      <Card>
        <CardHeader
          title={t('hub.sources.title')}
          description={t('hub.sources.hint')}
          action={canEdit ? <Button icon={<Plus className="size-4" />} onClick={() => setAdding(true)} data-testid="add-source">{t('hub.sources.add')}</Button> : undefined}
        />
        <CardBody className="space-y-3">
          {canEdit && (
            <label className="block text-[0.875rem]">{t('hub.sources.logo')}
              <input type="file" accept="image/png,image/webp,image/svg+xml" className="mt-1 block w-full text-[0.875rem]" data-testid="project-logo" onChange={(e) => { const f = e.target.files?.[0]; if (f) logo.mutate(f) }} />
            </label>
          )}
          {data.sources.length === 0
            ? <EmptyState icon={<Globe className="size-6" />} title={t('hub.sources.emptyTitle')} body={t('hub.sources.emptyBody')} />
            : (
              <>
                {data.sources.length > 1 && (
                  <RankedRingBoard
                    testId="sources-ranking"
                    initialMetric="leads"
                    rows={data.sources.map((src, index): RankedRow => ({
                      key: `${src.type}-${src.id}`,
                      label: sourceLabel(src),
                      color: ramp[index % ramp.length],
                      values: { leads: src.leads, qualified: src.qualified, sales: src.sales, rate: src.conversion_rate },
                    }))}
                    metrics={[
                      { key: 'leads', label: t('hub.sources.metrics.leads'), format: (v) => String(v) },
                      { key: 'qualified', label: t('hub.sources.metrics.qualified'), format: (v) => String(v) },
                      { key: 'sales', label: t('hub.sources.metrics.sales'), format: (v) => String(v) },
                      { key: 'rate', label: t('hub.sources.conversionShort'), format: (v) => `${v}%`, additive: false },
                    ]}
                  />
                )}
                <BoardGrid min="20rem" testId="source-cards">
                  {data.sources.map((source) => {
                    const Icon = ICON[source.type]
                    const tone = source.status === 'connected' ? (source.tracking_health === 'quiet' ? 'warn' : 'good') : source.status === 'error' ? 'bad' : 'neutral'
                    const health = source.tracking_health !== 'not_applicable' ? t(`hub.sources.health.${source.tracking_health}`) : null
                    const last = source.last_lead_at ? t('hub.sources.last', { when: formatLastSeen(source.last_lead_at, i18n.language) }) : t('hub.sources.noneYet')

                    return (
                      <div key={`${source.type}-${source.id}`} className="min-w-0" data-testid="source-card" data-type={source.type} data-status={source.status}>
                        <BoardCard
                          title={sourceLabel(source)}
                          icon={Icon}
                          tone={tone}
                          figure={source.type === 'call' ? undefined : source.leads}
                          share={source.conversion_rate}
                          what={source.type === 'call' ? <span className="t-caption">{t(`hub.sources.types.${source.type}`)}</span> : (
                            <div className="flex flex-wrap gap-1.5">
                              {(['leads', 'qualified', 'appointments', 'sales'] as const).map((k) => <MetricPill key={k} label={t(`hub.sources.metrics.${k}`)} value={String(source[k])} />)}
                              <MetricPill label={t('hub.sources.conversionShort')} value={source.conversion_rate === null ? null : `${source.conversion_rate}%`} />
                            </div>
                          )}
                          decision={<span className="block min-w-0 truncate" title={[health, last].filter(Boolean).join(' · ')}>{[health, last].filter(Boolean).join(' · ')}</span>}
                          foot={
                            <>
                              <Link to={open(source)} className="t-small font-semibold text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center" data-testid="source-name">{t(`hub.sources.types.${source.type}`)}</Link>
                              <Badge tone={TONE[source.status]}>{t(`hub.sources.status.${source.status}`)}</Badge>
                              {canEdit && source.type === 'platform_form' && (
                                <span className="flex flex-wrap gap-1.5" data-testid="mapping-actions">
                                  <Button size="sm" variant="ghost" loading={mappingAct.isPending} onClick={() => mappingAct.mutate({ id: source.id, active: !source.is_active })} data-testid="mapping-toggle">{t(source.is_active ? 'hub.sources.pause' : 'hub.sources.resume')}</Button>
                                  <Button size="sm" variant="ghost" loading={mappingAct.isPending} onClick={() => { if (window.confirm(t('hub.sources.removeConfirm'))) mappingAct.mutate({ id: source.id, remove: true }) }} data-testid="mapping-remove">{t('hub.sources.remove')}</Button>
                                </span>
                              )}
                            </>
                          }
                        />
                      </div>
                    )
                  })}
                </BoardGrid>
              </>
            )}
        </CardBody>
      </Card>

      {(compare?.pages.length ?? 0) > 1 && (
        <Card data-testid="page-comparison">
          <CardHeader title={t('hub.sources.compare')} description={t('hub.sources.compareHint', { days: compare!.days })} />
          <CardBody>
            <div className="space-y-3">
              <RankedRingBoard
                testId="page-comparison-ranking"
                initialMetric="leads"
                rows={compare!.pages.map((p, i): RankedRow => ({
                  key: p.id, label: p.name, color: brandRamp(Math.max(3, compare!.pages.length))[i % Math.max(3, compare!.pages.length)], href: `/tracking/forms/${p.id}`,
                  values: { views: p.views, leads: p.leads, qualified: p.qualified, appointments: p.appointments, sales: p.sales, rate: p.conversion_rate },
                }))}
                metrics={[
                  ...(['leads', 'views', 'qualified', 'appointments', 'sales'] as const).map((k) => ({ key: k as string, label: t(`hub.sources.columns.${k}`), format: (v: number) => String(v) })),
                  { key: 'rate', label: t('hub.sources.columns.rate'), format: (v: number) => `${v}%`, additive: false },
                ]}
              />
              <BoardGrid min="16rem">
                {compare!.pages.map((p) => (
                  <BoardCard
                    key={p.id}
                    testId="comparison-row"
                    tone={p.conversion_rate === null ? 'neutral' : p.conversion_rate > 0 ? 'good' : 'warn'}
                    title={p.name}
                    figure={<span dir="ltr">{p.conversion_rate === null ? '—' : `${p.conversion_rate}%`}</span>}
                    what={<span className="tabular-nums" dir="ltr">{t('hub.sources.columns.views')}: <strong>{p.views}</strong> · {t('hub.sources.columns.leads')}: <strong>{p.leads}</strong></span>}
                    decision={<span className="tabular-nums" dir="ltr">{t('hub.sources.columns.qualified')}: <strong>{p.qualified}</strong> · {t('hub.sources.columns.sales')}: <strong>{p.sales}</strong></span>}
                    foot={<Link to={`/tracking/forms/${p.id}`} className="text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center">{p.name}</Link>}
                  />
                ))}
              </BoardGrid>
            </div>
          </CardBody>
        </Card>
      )}

      <Modal open={adding} onClose={() => setAdding(false)} title={t('hub.sources.add')} description={t('hub.sources.addHint')}>
        <ul className="grid gap-2 sm:grid-cols-2" data-testid="add-source-options">
          {ADD.map(({ key, icon: Icon }) => {
            const body = <><Icon className="size-5 shrink-0 text-[var(--brand)]" aria-hidden /><span className="font-medium">{t(`hub.sources.types.${key}`)}</span></>
            const className = 'pressable flex min-h-12 w-full items-center gap-2 rounded-xl border border-[var(--color-line)] p-3 text-start hover:bg-[var(--color-surface-muted)]'

            if (key === 'landing_page' || key === 'platform_form') {
              return <li key={key}><button type="button" className={className} data-testid={`add-${key}`} onClick={() => { setAdding(false); setKind(key === 'landing_page' ? 'page' : 'platform') }}>{body}</button></li>
            }

            return <li key={key}><Link to={key === 'import' ? `/integrations?import=1&project=${projectId}` : `/integrations?project=${projectId}`} className={className} data-testid={`add-${key}`}>{body}</Link></li>
          })}
        </ul>
      </Modal>

      {kind === 'page' && <NewPageDialog projectId={projectId} projectName={projectName} onClose={() => setKind(null)} />}
      {kind === 'platform' && <ConnectFormDialog projectId={projectId} onClose={() => setKind(null)} />}
    </div>
  )
}

function NewPageDialog({ projectId, projectName, onClose }: { projectId: string; projectName: string; onClose: () => void }) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [name, setName] = useState(projectName)
  const [template, setTemplate] = useState<PageTemplate>('real_estate_lead')

  const create = useMutation({
    mutationFn: () => createForm({ name, project_id: projectId, template: 'real_estate_interest', headline: projectName, page: { template } } as Parameters<typeof createForm>[0]),
    onSuccess: (r) => navigate(`/tracking/forms/${r.form.id}`),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Modal open onClose={onClose} title={t('hub.sources.newPage')} footer={<><Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button><Button loading={create.isPending} disabled={!name.trim()} onClick={() => create.mutate()} data-testid="new-page-create">{t('hub.sources.createPage')}</Button></>}>
      <div className="space-y-3">
        <Input label={t('hub.forms.name')} value={name} onChange={(e) => setName(e.target.value)} data-testid="new-page-name" />
        <OptionChips label={t('hub.page.builder.template')} testId="new-page-template" value={template} onChange={(k) => setTemplate(k as PageTemplate)} options={TEMPLATES.map((k) => ({ key: k, label: t(`hub.page.templates.${k}`) }))} />
        <p className="t-caption">{t(`hub.page.templateHint.${template}`)}</p>
      </div>
    </Modal>
  )
}
