import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Tags } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, CardHeader, Input } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { apiPatch } from '@/lib/api'
import { applyStageLabels } from '@/lib/stageLabels'
import { useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

export const NAMEABLE_STAGES = ['new', 'contacted', 'qualified', 'appointment', 'negotiation', 'won', 'lost'] as const

/** The workspace's own words for the sales stages: a blank keeps the product's word. The stages themselves stay the same, so every count and list agrees. */
export function StageLabelsCard({ labels }: { labels: Record<string, string> | undefined }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [draft, setDraft] = useState<Record<string, string>>(labels ?? {})

  const save = useMutation({
    mutationFn: () => apiPatch<{ settings: { stage_labels?: Record<string, string> | null } }>('/settings', { stage_labels: Object.fromEntries(NAMEABLE_STAGES.map((k) => [k, draft[k] ?? ''])) }),
    onSuccess: (data) => {
      const saved = data.settings.stage_labels ?? {}
      applyStageLabels(saved)
      const branding = useAuth.getState().branding
      if (branding) useAuth.getState().setBranding({ ...branding, stage_labels: saved })
      toast(t('settings.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Card data-testid="stage-labels">
      <CardHeader title={t('stageLabels.title')} description={t('stageLabels.hint')} />
      <CardBody className="space-y-3">
        <div className="grid gap-2 sm:grid-cols-2">
          {NAMEABLE_STAGES.map((key) => (
            <Input key={key} label={t(`status.${key}`)} maxLength={30} value={draft[key] ?? ''} data-testid={`stage-label-${key}`}
              onChange={(e) => setDraft((prev) => ({ ...prev, [key]: e.target.value }))} />
          ))}
        </div>
        <Button icon={<Tags className="size-4" />} loading={save.isPending} data-testid="stage-labels-save" onClick={() => save.mutate()}>{t('common.save')}</Button>
      </CardBody>
    </Card>
  )
}
