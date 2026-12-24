import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Camera, Copy, Eye, Link2, Pause, Play, ShieldOff } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, Button, Card, CardBody, CardHeader, Skeleton } from '@/components/ui'
import { DraftPreviewDrawer } from '@/components/reports/ShareTab'
import { createShare, fetchShares, revokeShare, shareAction } from '@/features/reportShares'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

const PRESETS = ['executive_management', 'marketing', 'sales', 'client'] as const
type Preset = (typeof PRESETS)[number]

/**
 * This project's reports, made here and nowhere else needed: look first (nothing is saved), then a live link that
 * stays current or a saved copy that never changes. Each row copies, pauses or stops its link.
 */
export function ProjectLiveReports({ projectId, projectName }: { projectId: string; projectName: string }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [previewing, setPreviewing] = useState<Preset | null>(null)
  const { data, isLoading } = useQuery({ queryKey: ['report-shares'], queryFn: fetchShares })
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['report-shares'] })

  const copy = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url)
      toast(t('share.copied'), 'success')
    } catch {
      toast(url, 'info')
    }
  }

  const make = useMutation({
    mutationFn: async ({ preset, saved }: { preset: Preset; saved: boolean }) => {
      const created = await createShare({ name: `${projectName} — ${t(`share.template.${preset}`)}`, preset, project_id: projectId })

      return saved ? shareAction(created.share.id, 'snapshot') : created
    },
    onSuccess: (result) => { toast(t('share.projectCreated'), 'success'); void copy(result.share.url); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const act = useMutation({
    mutationFn: async ({ kind, id }: { kind: 'pause' | 'resume' | 'revoke'; id: string }) => (kind === 'revoke' ? revokeShare(id) : shareAction(id, kind)),
    onSuccess: refresh,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const rows = (data?.shares ?? []).filter((share) => share.project?.id === projectId)

  return (
    <Card data-testid="project-live-reports">
      <CardHeader title={t('share.projectTitle')} description={t('share.projectHint')} />
      <CardBody className="space-y-3">
        <ul className="grid gap-2 sm:grid-cols-2">
          {PRESETS.map((preset) => (
            <li key={preset} className="flex min-w-0 items-center justify-between gap-2 rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)] px-3 py-2">
              <span className="min-w-0 truncate font-medium" title={t(`share.template.${preset}`)}>{t(`share.template.${preset}`)}</span>
              <span className="flex shrink-0 gap-1">
                <Button size="icon" variant="outline" aria-label={t('share.preview')} title={t('share.preview')} icon={<Eye className="size-4" aria-hidden />} onClick={() => setPreviewing(preset)} data-testid={`project-report-preview-${preset}`} />
                <Button size="icon" aria-label={t('share.gallery.live')} title={t('share.gallery.live')} icon={<Link2 className="size-4" aria-hidden />} loading={make.isPending && make.variables?.preset === preset && !make.variables.saved} onClick={() => make.mutate({ preset, saved: false })} data-testid={`project-report-${preset}`} />
                <Button size="icon" variant="secondary" aria-label={t('share.gallery.saved')} title={t('share.gallery.saved')} icon={<Camera className="size-4" aria-hidden />} loading={make.isPending && make.variables?.preset === preset && make.variables.saved} onClick={() => make.mutate({ preset, saved: true })} data-testid={`project-report-saved-${preset}`} />
              </span>
            </li>
          ))}
        </ul>
        {isLoading ? <Skeleton className="h-16" /> : rows.length === 0 ? <p className="t-caption">{t('share.emptyTitle')}</p> : (
          <ul className="divide-y divide-[var(--color-line)]">
            {rows.map((share) => (
              <li key={share.id} className="flex flex-wrap items-center justify-between gap-2 py-2" data-testid="project-report-row">
                <a href={share.url} target="_blank" rel="noreferrer" title={share.name} className="min-w-0 max-w-full truncate font-medium underline-offset-2 hover:underline">{share.name}</a>
                <span className="flex items-center gap-1.5">
                  {share.kind === 'snapshot' && <Badge tone="info">{t('share.snapshot')}</Badge>}
                  <Badge tone={share.status === 'active' ? 'success' : 'neutral'}>{t(`share.status.${share.status}`)}</Badge>
                  <Button size="icon" variant="ghost" aria-label={t('share.copy')} title={t('share.copy')} icon={<Copy className="size-4" aria-hidden />} disabled={share.status === 'revoked'} onClick={() => void copy(share.url)} data-testid="project-report-copy" />
                  {share.kind !== 'snapshot' && share.status === 'active' && <Button size="icon" variant="ghost" aria-label={t('share.pause')} title={t('share.pause')} icon={<Pause className="size-4" aria-hidden />} loading={act.isPending} onClick={() => act.mutate({ kind: 'pause', id: share.id })} data-testid="project-report-pause" />}
                  {share.kind !== 'snapshot' && share.status === 'paused' && <Button size="icon" variant="ghost" aria-label={t('share.resume')} title={t('share.resume')} icon={<Play className="size-4" aria-hidden />} loading={act.isPending} onClick={() => act.mutate({ kind: 'resume', id: share.id })} data-testid="project-report-resume" />}
                  {share.status !== 'revoked' && <Button size="icon" variant="ghost" aria-label={t('share.revoke')} title={t('share.revoke')} icon={<ShieldOff className="size-4" aria-hidden />} loading={act.isPending} onClick={() => act.mutate({ kind: 'revoke', id: share.id })} data-testid="project-report-revoke" />}
                </span>
              </li>
            ))}
          </ul>
        )}
      </CardBody>
      <DraftPreviewDrawer open={previewing !== null} body={previewing ? { name: `${projectName} — ${t(`share.template.${previewing}`)}`, preset: previewing, project_id: projectId } : null} onClose={() => setPreviewing(null)} />
    </Card>
  )
}
