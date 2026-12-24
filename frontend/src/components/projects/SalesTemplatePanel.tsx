import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Building2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, CardHeader, Skeleton } from '@/components/ui'
import { CostEntriesPanel } from '@/components/projects/CostEntriesPanel'
import { OptionChips } from '@/components/boards/FilterChips'
import { fetchSalesTemplate, saveSalesTemplate, type SalesTemplateInput } from '@/features/realEstate'
import { useApiError } from '@/hooks/useApiError'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'

const num = (list: number[], suffix?: string) => list.map((n) => ({ key: String(n), label: suffix ? `${n} ${suffix}` : String(n) }))

/** A caption over its chips, the same shape everywhere on this panel. */
function Row({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="min-w-0 space-y-1">
      <p className="truncate text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={label}>{label}</p>
      {children}
    </div>
  )
}

/**
 * The real-estate template of one project: on or off, which stages its customers pass through, how long a
 * hold lasts and which visit collisions are refused. Every press saves; turning it off leaves the data alone.
 */
export function SalesTemplatePanel({ projectId, canEdit }: { projectId: string; canEdit: boolean }) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data } = useQuery({ queryKey: ['sales-template', projectId], queryFn: () => fetchSalesTemplate(projectId) })

  const save = useMutation({
    mutationFn: (input: SalesTemplateInput) => saveSalesTemplate(projectId, input),
    onSuccess: (next) => {
      queryClient.setQueryData(['sales-template', projectId], next)
      void queryClient.invalidateQueries({ queryKey: ['opportunity'] })
      toast(t('common.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (!data) return <Skeleton className="h-16" />

  const c = data.config
  const patch = (config: NonNullable<SalesTemplateInput['config']>) => canEdit && save.mutate({ template: 'real_estate', config })
  const rules = (rule: Partial<typeof c.visit_rules>) => patch({ visit_rules: { ...c.visit_rules, ...rule } })
  const toggle = (stage: string) => patch({ stages: c.stages.includes(stage) ? c.stages.filter((s) => s !== stage) : [...c.stages, stage] })

  return (
    <>
    <Card data-testid="sales-template">
      <CardHeader
        title={t('realEstate.template.title')}
        action={
          <OptionChips label={t('realEstate.template.title')} testId="sales-template-switch" value={data.active ? 'on' : 'off'}
            options={[{ key: 'off', label: t('realEstate.template.off') }, { key: 'on', label: t('realEstate.template.on') }]}
            onChange={(key) => canEdit && save.mutate({ template: key === 'on' ? 'real_estate' : null })} />
        }
      />
      {data.active && (
        <CardBody className="grid gap-3 sm:grid-cols-2" data-testid="sales-template-config">
          <div className="sm:col-span-2">
            <Row label={t('realEstate.template.stages')}>
              <div className="flex flex-wrap gap-1" role="group" aria-label={t('realEstate.template.stages')} data-testid="sales-template-stages">
                {data.stages.map((stage) => {
                  const on = c.stages.includes(stage)
                  const fixed = data.fixed_stages.includes(stage)

                  return (
                    <button key={stage} type="button" aria-pressed={on} disabled={fixed || !canEdit} data-testid={`sales-stage-${stage}`} onClick={() => toggle(stage)}
                      className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] line-through', fixed && 'opacity-70')}>
                      {t(`status.${stage}`)}
                    </button>
                  )
                })}
              </div>
            </Row>
          </div>
          <Row label={t('realEstate.template.holdDays')}><OptionChips label={t('realEstate.template.holdDays')} testId="sales-hold" value={String(c.hold_days)} options={num([1, 2, 3, 5, 7, 14], t('realEstate.template.day'))} onChange={(k) => patch({ hold_days: Number(k) })} /></Row>
          <Row label={t('realEstate.template.capacity')}><OptionChips label={t('realEstate.template.capacity')} testId="sales-capacity" value={String(c.visit_rules.capacity_per_slot ?? '')} options={[{ key: '', label: t('realEstate.template.noLimit') }, ...num([1, 2, 3, 5, 10])]} onChange={(k) => rules({ capacity_per_slot: k === '' ? null : Number(k) })} /></Row>
          <Row label={t('realEstate.template.collisions')}>
            <div className="flex flex-wrap gap-1" role="group" aria-label={t('realEstate.template.collisions')}>
              {(['rep_overlap', 'unit_overlap'] as const).map((rule) => (
                <button key={rule} type="button" aria-pressed={c.visit_rules[rule]} disabled={!canEdit} data-testid={`sales-rule-${rule}`} onClick={() => rules({ [rule]: !c.visit_rules[rule] })}
                  className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', c.visit_rules[rule] ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                  {t(`realEstate.template.${rule}`)}
                </button>
              ))}
            </div>
          </Row>
          <Row label={t('realEstate.template.buffer')}><OptionChips label={t('realEstate.template.buffer')} testId="sales-buffer" value={String(c.visit_rules.buffer_minutes)} options={num([0, 15, 30, 60], t('realEstate.template.minute'))} onChange={(k) => rules({ buffer_minutes: Number(k) })} /></Row>
          <Row label={t('realEstate.template.stallDays')}><OptionChips label={t('realEstate.template.stallDays')} testId="sales-stall" value={String(c.stall_days)} options={num([3, 5, 7, 14, 30], t('realEstate.template.day'))} onChange={(k) => patch({ stall_days: Number(k) })} /></Row>
          <Row label={t('realEstate.template.noReplyHours')}><OptionChips label={t('realEstate.template.noReplyHours')} testId="sales-noreply" value={String(c.no_reply_hours)} options={num([4, 24, 48, 72], t('realEstate.template.hour'))} onChange={(k) => patch({ no_reply_hours: Number(k) })} /></Row>
        </CardBody>
      )}
      {!data.active && <CardBody><p className="t-caption flex items-center gap-1.5"><Building2 className="size-4" aria-hidden />{t('realEstate.template.offHint')}</p></CardBody>}
    </Card>
    {data.active && can.has(user, 'spend.view') && <CostEntriesPanel projectId={projectId} />}
    </>
  )
}
