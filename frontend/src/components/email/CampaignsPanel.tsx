import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BarChart3, CalendarClock, Send, Users, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, EmptyState, ErrorState, Input, Skeleton } from '@/components/ui'
import { ChoiceChips } from '@/components/messaging/ChoiceChips'
import { FilterChips } from '@/components/boards/FilterChips'
import { useUi } from '@/stores/ui'
import { can, useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'
import { apiGet } from '@/lib/api'
import { ApiError } from '@/lib/apiError'
import {
  approveCampaign, cancelCampaign, CAMPAIGN_PLATFORMS, CAMPAIGN_STATUSES, createCampaign, fetchCampaigns, previewAudience, resendFailed, startAt, type CampaignFilters, type MessageCampaign, type StartChoice,
} from '@/features/messageCampaigns'
import { projectListQuery } from '@/features/leads'
import { CampaignSteps } from '@/components/email/CampaignSteps'
import { CampaignReportBoard } from './CampaignReportBoard'

interface TemplateOption { uuid: string; name: string }

/**
 * Bulk email: choose the saved email and who it goes to, see how many people that is, and only then approve.
 * Nothing leaves before the approval, and the approval is for the count that was shown.
 */
export function CampaignsPanel() {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const editable = can.editMessages(useAuth((s) => s.user))
  const lockedTitle = editable ? undefined : t('studio.readOnly')
  const [name, setName] = useState('')
  const [template, setTemplate] = useState('')
  const [status, setStatus] = useState('')
  const [platform, setPlatform] = useState('')
  const [project, setProject] = useState('')
  const [start, setStart] = useState<StartChoice>('now')
  const [picked, setPicked] = useState('')
  const [openReport, setOpenReport] = useState('')

  const list = useQuery({ queryKey: ['message-campaigns'], queryFn: fetchCampaigns })
  const templates = useQuery({
    queryKey: ['message-templates', 'email-options'],
    queryFn: async () => (await apiGet<{ templates: TemplateOption[] }>('/message-templates', { channel: 'email' })).templates,
  })
  const projects = useQuery(projectListQuery)
  const filters: CampaignFilters = { statuses: status ? [status] : [], platforms: platform ? [platform] : [], project_uuids: project ? [project] : [] }
  const audience = useQuery({ queryKey: ['message-campaigns', 'audience', status, platform, project], queryFn: () => previewAudience(filters) })

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['message-campaigns'] })
  const create = useMutation({
    mutationFn: () => createCampaign({ name: name.trim(), template_uuid: template, filters }),
    onSuccess: () => { setName(''); toast(t('emailCampaigns.saved'), 'success'); refresh() },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const approve = useMutation({
    mutationFn: (c: MessageCampaign) => approveCampaign(c.uuid, c.audience_count, when),
    onSuccess: () => { toast(t(when ? 'emailCampaigns.scheduledToast' : 'emailCampaigns.approved'), 'success'); refresh() },
    onError: (e) => { toast(translateError(e), 'error'); refresh() },
  })
  const resend = useMutation({
    mutationFn: (uuid: string) => resendFailed(uuid),
    onSuccess: () => { toast(t('emailCampaigns.report.drafted'), 'success'); refresh() },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const cancel = useMutation({ mutationFn: (uuid: string) => cancelCampaign(uuid), onSuccess: refresh, onError: (e) => toast(translateError(e), 'error') })

  if (list.isLoading || templates.isLoading) return <Skeleton className="h-64" />
  if (list.isError || !list.data) {
    // A refusal is not fixed by trying again: say it plainly and offer no retry.
    const refused = list.error instanceof ApiError && list.error.status === 403
    return <ErrorState message={refused ? translateError(list.error) : undefined} onRetry={refused ? undefined : () => void list.refetch()} />
  }

  const count = audience.data?.count ?? 0
  const when = startAt(start, picked)
  // A time in the past, or under two minutes away, is not a schedule; the server refuses it too.
  const startOk = start === 'now' || (when !== null && when.getTime() > Date.now() + 2 * 60_000)
  const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString(i18n.language, { dateStyle: 'medium', timeStyle: 'short' }) : '')
  const ready = name.trim() !== '' && template !== '' && count > 0

  return (
    <div className="space-y-3" data-testid="campaigns-panel">
      <Card>
        <CardBody className="space-y-3">
          <Input label={t('emailCampaigns.name')} value={name} onChange={(e) => setName(e.target.value)} maxLength={120} data-testid="campaign-name" />
          <ChoiceChips
            label={t('emailCampaigns.template')} value={template} onChange={setTemplate} testId="campaign-template"
            options={(templates.data ?? []).map((x) => ({ key: x.uuid, label: x.name, title: x.name }))}
          />
          <FilterChips
            label={t('emailCampaigns.who')} value={status} onChange={setStatus} allLabel={t('studio.all')} testId="campaign-status"
            options={CAMPAIGN_STATUSES.map((key) => ({ key, label: t(`status.${key}`) }))}
          />
          <FilterChips
            label={t('emailCampaigns.source')} value={platform} onChange={setPlatform} allLabel={t('studio.all')} testId="campaign-platform"
            options={CAMPAIGN_PLATFORMS.map((key) => ({ key, label: t(`platforms.${key}`) }))}
          />
          {(projects.data ?? []).length > 0 && (
            <FilterChips
              label={t('emailCampaigns.project')} value={project} onChange={setProject} allLabel={t('studio.all')} testId="campaign-project"
              options={(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))}
            />
          )}
          <div className="flex items-center gap-3">
            <span className="inline-flex items-center gap-1.5 text-[0.875rem] text-[var(--color-ink-muted)]" data-testid="campaign-audience">
              <Users className="size-4" aria-hidden />{audience.isLoading ? '…' : t('emailCampaigns.audience', { n: count })}
            </span>
            <Button size="sm" className="ms-auto" disabled={!ready || !editable} title={lockedTitle} loading={create.isPending} onClick={() => create.mutate()} data-testid="campaign-save">
              {t('emailCampaigns.save')}
            </Button>
          </div>
        </CardBody>
      </Card>

      {list.data.campaigns.some((c) => c.status === 'draft') && (
        <Card>
          <CardBody className="space-y-2">
            <ChoiceChips
              label={t('emailCampaigns.start.label')} value={start} onChange={(k) => setStart(k as StartChoice)} testId="campaign-start"
              options={(['now', 'evening', 'morning', 'pick'] as const)
                .filter((k) => k !== 'evening' || (startAt('evening', '')?.getTime() ?? 0) > Date.now() + 2 * 60_000)
                .map((k) => ({ key: k, label: t(`emailCampaigns.start.${k}`) }))}
            />
            {start === 'pick' && (
              <input type="datetime-local" value={picked} onChange={(e) => setPicked(e.target.value)} min={new Date(Date.now() + 3 * 60_000 - new Date().getTimezoneOffset() * 60_000).toISOString().slice(0, 16)}
                className="field" aria-label={t('emailCampaigns.start.pick')} data-testid="campaign-start-time" />
            )}
          </CardBody>
        </Card>
      )}

      {list.data.campaigns.length === 0 ? (
        <EmptyState title={t('emailCampaigns.empty')} />
      ) : (
        <div className="space-y-2">
          {list.data.campaigns.map((c) => (
            <Card key={c.uuid} data-testid={`campaign-${c.uuid}`}>
              <CardBody className="flex flex-wrap items-center gap-3">
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold" title={c.name}>{c.name}</p>
                  <p className="truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={c.template?.name}>{c.template?.name ?? '—'}</p>
                </div>
                <span className="text-[0.875rem]" data-testid={`campaign-state-${c.uuid}`}>
                  {t(`emailCampaigns.state.${c.status}`)}{c.status === 'scheduled' ? ` ${fmt(c.scheduled_at)}` : ''} · {c.status === 'done' ? t('emailCampaigns.result', { sent: c.queued_count, skipped: c.skipped_count }) : t('emailCampaigns.audience', { n: c.audience_count })}
                </span>
                {c.status === 'scheduled' && (c.filters as { _held?: { reason: string } } | null)?._held && (
                  <span className="rounded-full bg-[var(--color-danger)]/10 px-2 py-0.5 text-[0.8125rem] text-[var(--color-danger)]" data-testid={`campaign-held-${c.uuid}`}>
                    {t('emailCampaigns.held')}
                  </span>
                )}
                {(c.status === 'sending' || c.status === 'done' || c.status === 'failed') && (
                  <span className="flex w-full flex-wrap gap-1.5 text-[0.8125rem]" data-testid={`campaign-delivery-${c.uuid}`}>
                    {(['pending', 'sent', 'delivered', 'read', 'failed'] as const).map((k) => (
                      <span key={k} className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[var(--color-ink-muted)]" data-testid={`campaign-delivery-${c.uuid}-${k}`}>
                        {t(`emailCampaigns.delivery.${k}`)} {c.delivery?.[k] ?? 0}
                      </span>
                    ))}
                  </span>
                )}
                {(c.status === 'sending' || c.status === 'done') && (
                  <span className="flex w-full flex-wrap gap-1.5 text-[0.8125rem]" data-testid={`campaign-engagement-${c.uuid}`} title={t('emailCampaigns.engagement.note')}>
                    {(['opened', 'clicked'] as const).map((k) => (
                      <span key={k} className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[var(--color-ink-muted)]" data-testid={`campaign-engagement-${c.uuid}-${k}`}>
                        {t(`emailCampaigns.engagement.${k}`)} {c.engagement?.[k] ?? '—'}
                      </span>
                    ))}
                  </span>
                )}
                {(c.status === 'done' || c.status === 'failed') && (
                  <Button size="sm" variant="outline" icon={<BarChart3 className="size-4" />} aria-pressed={openReport === c.uuid} onClick={() => setOpenReport(openReport === c.uuid ? '' : c.uuid)} data-testid={`campaign-report-toggle-${c.uuid}`}>
                    {t('emailCampaigns.report.open')}
                  </Button>
                )}
                {c.status !== 'cancelled' && c.status !== 'failed' && !(c.filters as { follow_up_of?: string } | null)?.follow_up_of && <CampaignSteps key={`${c.uuid}-${(c.steps ?? []).map((x) => x.state).join()}`} campaign={c} templates={(templates.data ?? []).map((x) => ({ uuid: x.uuid, name: x.name }))} />}
                {openReport === c.uuid && <CampaignReportBoard uuid={c.uuid} onResend={() => resend.mutate(c.uuid)} resending={resend.isPending} />}
                {c.status === 'scheduled' && (
                  <Button size="sm" variant="outline" icon={<X className="size-4" />} disabled={!editable} title={lockedTitle} onClick={() => cancel.mutate(c.uuid)} data-testid={`campaign-cancel-${c.uuid}`}>
                    {t('emailCampaigns.cancelSchedule')}
                  </Button>
                )}
                {c.status === 'draft' && (
                  <>
                    <Button size="sm" icon={start === 'now' ? <Send className="size-4" /> : <CalendarClock className="size-4" />} disabled={!startOk || !editable} title={lockedTitle} loading={approve.isPending} onClick={() => approve.mutate(c)} data-testid={`campaign-approve-${c.uuid}`}>
                      {t(start === 'now' ? 'emailCampaigns.approve' : 'emailCampaigns.approveLater', { n: c.audience_count })}
                    </Button>
                    <Button size="sm" variant="outline" icon={<X className="size-4" />} disabled={!editable} title={lockedTitle} onClick={() => cancel.mutate(c.uuid)} data-testid={`campaign-cancel-${c.uuid}`}>
                      {t('emailCampaigns.cancel')}
                    </Button>
                  </>
                )}
              </CardBody>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}
