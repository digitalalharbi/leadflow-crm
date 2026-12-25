import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CornerDownLeft, Plus, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button } from '@/components/ui'
import { MAX_STEPS, saveCampaignSteps, STEP_DELAYS, type MessageCampaign } from '@/features/messageCampaigns'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

interface Draft { template_uuid: string; delay_hours: number }

/**
 * The follow-ups of one campaign: after the delay, whoever has not answered is offered the next saved email. A step
 * sends nothing by itself. When it falls due it writes a draft campaign into the list above, and that draft waits for
 * a person's approval of its audience like any other. Steps already written are shown and cannot be changed.
 */
export function CampaignSteps({ campaign, templates }: { campaign: MessageCampaign; templates: { uuid: string; name: string }[] }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const saved = campaign.steps ?? []
  const locked = saved.some((s) => s.state !== 'waiting')
  const [open, setOpen] = useState(false)
  const [rows, setRows] = useState<Draft[]>(saved.map((s) => ({ template_uuid: s.template?.uuid ?? '', delay_hours: s.delay_hours })))

  const save = useMutation({
    mutationFn: () => saveCampaignSteps(campaign.uuid, rows.filter((r) => r.template_uuid)),
    onSuccess: () => { toast(t('steps.saved'), 'success'); setOpen(false); void queryClient.invalidateQueries({ queryKey: ['message-campaigns'] }) },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const patch = (i: number, change: Partial<Draft>) => setRows((cur) => cur.map((r, k) => (k === i ? { ...r, ...change } : r)))

  return (
    <div className="flex w-full min-w-0 flex-col gap-2" data-testid={`steps-${campaign.uuid}`}>
      <div className="flex min-w-0 flex-wrap items-center gap-1.5">
        <CornerDownLeft className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
        {saved.length === 0 && <span className="text-[0.8125rem] text-[var(--color-ink-muted)]">{t('steps.none')}</span>}
        {saved.map((s) => (
          <span key={s.uuid} data-testid={`step-${s.uuid}`} data-state={s.state} title={t(`steps.state.${s.state}`)} className="inline-flex min-w-0 max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem]">
            <span className="shrink-0 font-semibold tabular-nums">{t('steps.after', { n: s.delay_hours / 24 })}</span>
            <span className="truncate text-[var(--color-ink-muted)]">{s.template?.name ?? '—'}</span>
            <span className="shrink-0 opacity-70">· {t(`steps.state.${s.state}`)}</span>
          </span>
        ))}
        {!locked && <Button size="sm" variant="ghost" onClick={() => setOpen((v) => !v)} data-testid={`steps-toggle-${campaign.uuid}`}>{saved.length ? t('steps.edit') : t('steps.add')}</Button>}
      </div>

      {open && !locked && (
        <div className="space-y-2 rounded-[var(--radius-card)] border border-[var(--color-line)] p-2" data-testid={`steps-editor-${campaign.uuid}`}>
          {rows.map((r, i) => (
            <div key={i} className="min-w-0 space-y-1.5" data-testid={`step-row-${i}`}>
              <div className="flex items-center gap-2">
                <OptionChips label={t('steps.delay')} testId={`step-delay-${i}`} value={String(r.delay_hours)} onChange={(k) => patch(i, { delay_hours: Number(k) })} options={STEP_DELAYS.map((h) => ({ key: String(h), label: t('steps.after', { n: h / 24 }) }))} />
                <Button size="sm" variant="ghost" className="ms-auto" aria-label={t('steps.remove')} onClick={() => setRows((cur) => cur.filter((_, k) => k !== i))}><Trash2 className="size-4" /></Button>
              </div>
              <OptionChips label={t('steps.template')} testId={`step-template-${i}`} value={r.template_uuid} onChange={(k) => patch(i, { template_uuid: k })} options={templates.map((x) => ({ key: x.uuid, label: x.name }))} />
            </div>
          ))}
          <div className="flex flex-wrap items-center gap-2">
            {rows.length < MAX_STEPS && (
              <Button size="sm" variant="outline" icon={<Plus className="size-4" />} onClick={() => setRows((cur) => [...cur, { template_uuid: templates[0]?.uuid ?? '', delay_hours: 72 }])} data-testid="step-add">{t('steps.addStep')}</Button>
            )}
            <span className="text-[0.8125rem] text-[var(--color-ink-muted)]">{t('steps.approvalNote')}</span>
            <Button size="sm" className="ms-auto" loading={save.isPending} onClick={() => save.mutate()} data-testid="steps-save">{t('steps.save')}</Button>
          </div>
        </div>
      )}
    </div>
  )
}
