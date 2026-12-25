import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ExternalLink, FileText, Pause, Play, Target, Trash2, Upload } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'
import { apiGet } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { Button, Card, CompactList, CompactRow, CardBody, CardHeader, Drawer, EmptyState, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { FileTargeting, NO_TARGETING, type Targeting } from '@/components/projects/FileTargeting'
import {
  deleteProjectFile, fetchProjectFiles, FILE_KINDS, updateProjectFile, uploadProjectFile,
  type FileKind, type ProjectFile,
} from '@/features/files'

/**
 * The material a project sells with.
 *
 * This is where the files the rest of the product reasons about come from, and
 * until now there was nowhere to put them: the chooser that picks a brochure
 * for a lead, the per-lead link whose opens feed the engagement score, and the
 * rule that sends one were all built against a table nobody could fill.
 *
 * Kind and language are asked for at upload rather than inferred from the
 * filename. They are what the chooser reads, and `عرض-استثماري-نهائي-2.pdf`
 * tells it nothing.
 */
export function ProjectFiles({ projectId }: { projectId: string }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const inputRef = useRef<HTMLInputElement>(null)

  const [kind, setKind] = useState<FileKind>('brochure')
  const [language, setLanguage] = useState('')
  const [targeting, setTargeting] = useState<Targeting>(NO_TARGETING)
  const [editing, setEditing] = useState<ProjectFile | null>(null)
  const [editTargeting, setEditTargeting] = useState<Targeting>(NO_TARGETING)

  const { data, isLoading } = useQuery({
    queryKey: ['project-files', projectId],
    queryFn: () => fetchProjectFiles(projectId),
  })

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['project-files', projectId] })

  const upload = useMutation({
    mutationFn: (file: File) =>
      uploadProjectFile(projectId, {
        file, kind, language: language || null,
        campaign: targeting.campaign || null,
        stages: targeting.stages,
        audience: targeting.audience || null,
      }),
    onSuccess: () => {
      toast(t('files.uploaded'), 'success')
      setTargeting(NO_TARGETING)
      refresh()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const toggle = useMutation({
    mutationFn: ({ id, is_active }: { id: string; is_active: boolean }) =>
      updateProjectFile(projectId, id, { is_active }),
    onSuccess: refresh,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const retarget = useMutation({
    mutationFn: () =>
      updateProjectFile(projectId, editing!.id, {
        campaign: editTargeting.campaign || null,
        stages: editTargeting.stages,
        audience: editTargeting.audience || null,
      }),
    onSuccess: () => {
      setEditing(null)
      refresh()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const remove = useMutation({
    mutationFn: (id: string) => deleteProjectFile(projectId, id),
    onSuccess: refresh,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <Skeleton className="h-40" />

  const files = data?.files ?? []

  return (
    <Card>
      <CardHeader title={t('files.projectTitle')} description={t('files.projectHint')} />
      <CardBody>
        <div className="flex flex-wrap items-end gap-2">
          <OptionChips
            label={t('files.kindLabel')}
            testId="file-kind"
            value={kind}
            onChange={(v) => setKind(v as FileKind)}
            options={FILE_KINDS.map((value) => ({ key: value, label: t(`files.kind.${value}`) }))}
          />

          {/* "Any" first, and it is a real answer rather than a missing one: a price list of numbers suits everybody. */}
          <OptionChips
            label={t('files.languageLabel')}
            testId="file-language"
            value={language}
            onChange={setLanguage}
            options={[
              { key: '', label: t('files.anyLanguage') },
              { key: 'ar', label: t('files.arabic') },
              { key: 'en', label: t('files.english') },
            ]}
          />

          <input
            ref={inputRef}
            type="file"
            className="sr-only"
            accept=".pdf,.png,.jpg,.jpeg,.webp,.doc,.docx,.ppt,.pptx,.xls,.xlsx"
            onChange={(e) => {
              const file = e.target.files?.[0]

              if (file) upload.mutate(file)
              // Cleared, so choosing the same file twice fires the change again.
              e.target.value = ''
            }}
          />

          <Button
            icon={<Upload className="size-4" />}
            loading={upload.isPending}
            onClick={() => inputRef.current?.click()}
            data-testid="upload-project-file"
          >
            {t('files.upload')}
          </Button>
        </div>

        {/* Who the next upload is for. Collapsed to a line until asked: most
            files are for anybody, and a form that always shows five fields about
            targeting is a form that makes every upload feel like a decision. */}
        <details className="mt-3" data-testid="upload-targeting">
          <summary className="t-small cursor-pointer text-[var(--color-ink-muted)]">{t('files.targetingSummary')}</summary>
          <div className="mt-2">
            <FileTargeting value={targeting} onChange={setTargeting} />
          </div>
        </details>

        {files.length === 0 ? (
          <div className="mt-4" data-testid="project-files-empty"><EmptyState className="py-8" icon={<FileText className="size-6" />} title={t('files.none')} /></div>
        ) : (
          <CompactList testId="project-files" className="mt-4">
            {files.map((file) => (
              <CompactRow
                key={file.id}
                testId={`project-file-${file.id}`}
                icon={FileText}
                tone={file.is_active ? 'good' : 'neutral'}
                mark={file.is_active ? t('files.live') : t('files.paused')}
                title={file.name}
                subtitle={[
                  t(`files.kind.${file.kind}`),
                  file.language,
                  file.campaign,
                  file.audience ? t(`files.audienceOf.${file.audience}`) : null,
                  file.stages.length > 0 ? file.stages.map((stage) => t(`status.${stage}`)).join(' · ') : null,
                  !file.language && !file.campaign && !file.audience && file.stages.length === 0 ? t('files.anyLanguage') : null,
                ].filter(Boolean).join(' · ')}
                action={
                  <span className="flex items-center gap-0.5">
                    {/* A five-minute link signed for this one file: opens in a tab without exposing the session. */}
                    <Button
                      size="icon"
                      variant="ghost"
                      aria-label={t('files.open')}
                      title={t('files.open')}
                      data-testid={`open-file-${file.id}`}
                      icon={<ExternalLink className="size-4" />}
                      onClick={async () => {
                        try {
                          const { url } = await apiGet<{ url: string }>(`/projects/${projectId}/files/${file.id}/link`)
                          window.open(url, '_blank', 'noopener')
                        } catch (caught) {
                          toast(translateError(caught), 'error')
                        }
                      }}
                    />
                    {/* Paused rather than deleted is the usual answer for a price list that is out of date: issued shares keep their open counts, and nobody is sent it again. */}
                    <Button
                      size="icon"
                      variant="ghost"
                      aria-label={file.is_active ? t('files.pause') : t('files.resume')}
                      title={file.is_active ? t('files.pause') : t('files.resume')}
                      data-testid={`toggle-file-${file.id}`}
                      icon={file.is_active ? <Pause className="size-4" /> : <Play className="size-4" />}
                      onClick={() => toggle.mutate({ id: file.id, is_active: !file.is_active })}
                    />
                    <Button
                      size="icon"
                      variant="ghost"
                      aria-label={t('files.target')}
                      title={t('files.target')}
                      data-testid={`target-file-${file.id}`}
                      icon={<Target className="size-4" />}
                      onClick={() => {
                        setEditing(file)
                        setEditTargeting({ campaign: file.campaign ?? '', stages: file.stages, audience: file.audience ?? '' })
                      }}
                    />
                    <Button size="icon" variant="ghost" aria-label={t('common.delete')} onClick={() => remove.mutate(file.id)} icon={<Trash2 className="size-4" />} />
                  </span>
                }
              />
            ))}
          </CompactList>
        )}
      </CardBody>

      <Drawer
        open={Boolean(editing)}
        onClose={() => setEditing(null)}
        testId="file-target-drawer"
        title={editing?.name}
        footer={
          <>
            <Button variant="ghost" onClick={() => setEditing(null)}>{t('common.cancel')}</Button>
            <Button loading={retarget.isPending} onClick={() => retarget.mutate()} data-testid="save-targeting">
              {t('common.save')}
            </Button>
          </>
        }
      >
        <FileTargeting value={editTargeting} onChange={setEditTargeting} />
      </Drawer>
    </Card>
  )
}
