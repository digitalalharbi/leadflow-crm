import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleCheck, CircleHelp, CircleX, ClipboardCheck, Sparkles, UserRound, Workflow } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchQualificationOptions, fetchScoreBreakdown, saveQualification } from '@/features/conversations'
import { useUi } from '@/stores/ui'
import { useAuth } from '@/stores/auth'
import { sees } from '@/lib/permissions'
import { useApiError } from '@/hooks/useApiError'
import { formatBudgetRange } from '@/lib/format'
import {
  Badge, Button, Card, CardBody, CardHeader, Input, Modal, TemperatureBadge,
} from '@/components/ui'
import { RingProgress } from '@/components/visual'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { QualificationRulesRead } from '@/components/leads/QualificationRulesRead'
import { OptionChips } from '@/components/boards/FilterChips'
import type { QualificationGaps } from '@/features/leads'
import type { Lead, QualificationInput } from '@/types/api'
import { cn } from '@/lib/cn'

const STATUS_TONE = {
  unqualified: 'neutral',
  partially_qualified: 'warning',
  qualified: 'success',
  not_qualified: 'danger',
  needs_review: 'info',
  unreachable: 'warning',
} as const

/** A short fixed choice as chips, with its caption — never a dropdown. */
function Pick({ label, options, value, onChange, testId }: {
  label: string
  options: { key: string; label: string }[]
  value: string
  onChange: (key: string) => void
  testId: string
}) {
  return (
    <div className="min-w-0 space-y-1">
      <p className="truncate text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={label}>{label}</p>
      <OptionChips label={label} options={options} value={value} onChange={onChange} testId={testId} />
    </div>
  )
}

/**
 * What we know about the buyer, and why they score what they score.
 *
 * The score is never a bare number here: every rule that fired is listed with
 * its points, so a rep who disagrees can see which answer to change rather
 * than distrusting the whole thing.
 */
export function QualificationCard({ lead, gaps }: { lead: Lead; gaps?: QualificationGaps }) {
  const { t, i18n } = useTranslation()
  const [open, setOpen] = useState(false)
  // Property facts are asked only of a company that works with units; an older workspace keeps all of them.
  const property = sees(useAuth((s) => s.user), 'field.property_type')

  const { data: breakdown } = useQuery({
    queryKey: ['lead-score', lead.id],
    queryFn: () => fetchScoreBreakdown(lead.id),
  })

  const { data: options } = useQuery({
    queryKey: ['qualification-options'],
    queryFn: fetchQualificationOptions,
    staleTime: 60 * 60 * 1000,
  })

  const label = (field: keyof NonNullable<typeof options>, value: string | null) =>
    options?.[field]?.find((option) => option.value === value)?.label ?? null

  const rows: Array<[string, string | null]> = [
    [t('qualification.purpose'), label('purchase_purpose', lead.purchase_purpose)],
    [t('qualification.budget'), formatBudgetRange(lead.budget_min, lead.budget_max, 'SAR', i18n.language)],
    [t('qualification.paymentMethod'), label('payment_method', lead.payment_method)],
    ...(property ? [[t('qualification.financingStatus'), label('financing_status', lead.financing_status)]] as Array<[string, string | null]> : []),
    ...(property ? [[t('qualification.propertyType'), lead.preferred_property_type]] as Array<[string, string | null]> : []),
    [t('qualification.location'), lead.preferred_location],
    ...(property ? [[t('qualification.transaction'), label('transaction_type', lead.transaction_type ?? null)]] as Array<[string, string | null]> : []),
    ...(property ? [[t('qualification.district'), lead.preferred_district ?? null]] as Array<[string, string | null]> : []),
    ...(property ? [[t('qualification.bedrooms'), lead.bedrooms != null ? String(lead.bedrooms) : null]] as Array<[string, string | null]> : []),
    ...(property ? [[t('qualification.area'), lead.area_sqm != null ? `${lead.area_sqm} m²` : null]] as Array<[string, string | null]> : []),
    [t('qualification.nationality'), lead.nationality ?? null],
    [t('qualification.channel'), label('preferred_channel', lead.preferred_channel ?? null)],
    [t('qualification.timeline'), label('purchase_timeline', lead.purchase_timeline)],
    [
      t('qualification.appointmentInterest'),
      lead.appointment_interest === null
        ? null
        : lead.appointment_interest
          ? t('qualification.appointmentYes')
          : t('qualification.appointmentNo'),
    ],
    ...(property ? [[t('qualification.reservationIntent'), lead.reservation_intent ? t('qualification.appointmentYes') : null] as [string, string | null]] : []),
  ]

  const known = rows.filter(([, value]) => Boolean(value))

  return (
    <>
      <Card data-testid="qualification-card">
        <CardHeader
          title={t('qualification.title')}
          action={
            <div className="flex items-center gap-2">
              <Badge tone={STATUS_TONE[lead.qualification_status]} testId="qualification-status">
                {t(`qualification.status.${lead.qualification_status}`)}
              </Badge>
              <Button size="sm" variant="secondary" onClick={() => setOpen(true)} data-testid="qualify-open">
                <ClipboardCheck className="size-4" />
                {t('common.edit')}
              </Button>
            </div>
          }
        />
        <CardBody className="space-y-4">
          <div className="space-y-2" data-testid="qualification-decision" data-source={lead.qualification_source ?? ''}>
            <QualifyChips ids={[lead.id]} status={lead.qualification_status} testId="lead-qualify" />
            {(lead.qualification_source || lead.qualification_reason) && (
              <p className="flex min-w-0 items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="qualification-by">
                {lead.qualification_source === 'manual' ? <UserRound className="size-3.5 shrink-0" aria-hidden /> : <Workflow className="size-3.5 shrink-0" aria-hidden />}
                <span className="truncate" title={lead.qualification_note ?? undefined}>
                  {t(`qualify.source.${lead.qualification_source ?? 'none'}`)}
                  {lead.qualification_reason ? ` · ${t(`qualify.reason.${lead.qualification_reason}`, { defaultValue: lead.qualification_reason })}` : ''}
                </span>
              </p>
            )}
            {lead.qualification_criteria && lead.qualification_criteria.length > 0 && (
              <ul className="flex flex-wrap gap-1.5" data-testid="qualification-criteria">
                {lead.qualification_criteria.map((c) => {
                  const Icon = c.state === 'match' ? CircleCheck : c.state === 'no_match' ? CircleX : CircleHelp

                  return (
                    <li
                      key={c.key}
                      data-state={c.state}
                      title={`${t(`qualify.criteria.${c.key}.hint`)} — ${t(`qualify.state.${c.state}`)}`}
                      className={cn(
                        'inline-flex max-w-full items-center gap-1 rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium',
                        c.state === 'match' && 'bg-[color-mix(in_srgb,var(--color-status-won)_14%,transparent)] text-[var(--color-status-won)]',
                        c.state === 'no_match' && 'bg-[color-mix(in_srgb,var(--color-status-lost)_14%,transparent)] text-[var(--color-status-lost)]',
                        c.state === 'unknown' && 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
                      )}
                    >
                      <Icon className="size-3.5 shrink-0" aria-hidden />
                      <span className="truncate">{t(`qualify.criteria.${c.key}.name`)}{c.mode === 'required' ? ' *' : ''}</span>
                    </li>
                  )
                })}
              </ul>
            )}
          </div>

          <QualificationRulesRead projectId={lead.project?.id} />

          {known.length === 0 ? (
            <div className="py-2">
              <p className="text-sm text-[var(--color-ink-muted)]">{t('qualification.empty')}</p>
              <Button className="mt-3" onClick={() => setOpen(true)} data-testid="qualify-empty-cta">
                {t('qualification.action')}
              </Button>
            </div>
          ) : (
            <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
              {known.map(([key, value]) => (
                <div key={key} className="flex justify-between gap-3 text-sm">
                  <dt className="text-[var(--color-ink-muted)]">{key}</dt>
                  <dd className="text-end font-medium">{value}</dd>
                </div>
              ))}
            </dl>
          )}

          {gaps && gaps.total > 0 && (
            <div className="space-y-2" data-testid="qualification-gaps" data-next={gaps.next ?? ''}>
              <div className="flex items-center gap-3">
                <RingProgress value={gaps.percent} size={44} thickness={6} tone={gaps.percent >= 80 ? 'good' : gaps.percent >= 40 ? 'warn' : 'neutral'} label={t('qualification.gaps.title')} testId="gaps-ring">
                  <span className="text-[0.8125rem] font-extrabold tabular-nums" data-testid="gaps-percent">{gaps.percent}%</span>
                </RingProgress>
                <p className="text-[0.9375rem] font-semibold">
                  {gaps.next ? <>{t('qualification.gaps.next')}: <span className="text-[var(--brand)]" data-testid="gaps-next">{t(`qualification.gaps.q.${gaps.next}`)}</span></> : t('qualification.gaps.done')}
                </p>
              </div>
              {gaps.gaps.length > 0 && (
                <ul className="flex flex-wrap gap-1.5" data-testid="gaps-missing">
                  {gaps.gaps.map((key) => (
                    <li key={key} data-key={key} className="rounded-full border border-dashed border-[var(--color-border-strong)] px-2.5 py-0.5 text-[0.875rem] text-[var(--color-ink-muted)]">{t(`qualification.gaps.q.${key}`)}</li>
                  ))}
                </ul>
              )}
            </div>
          )}

          {breakdown && breakdown.reasons.length > 0 && (
            <div className="rounded-[var(--radius-card)] border border-[var(--color-line)] p-3" data-testid="score-reasons">
              <div className="mb-2 flex items-center justify-between">
                <p className="flex items-center gap-1.5 text-[0.9375rem] font-medium">
                  <Sparkles className="size-3.5 text-[var(--color-ink-muted)]" />
                  {t('qualification.scoreTitle')}
                </p>
                <div className="flex items-center gap-2">
                  <TemperatureBadge temperature={breakdown.temperature} />
                  <span className="tabular text-sm font-semibold">{breakdown.score}</span>
                </div>
              </div>

              <ul className="space-y-1">
                {breakdown.reasons.map((reason) => (
                  <li key={reason.key} className="flex items-center justify-between gap-3 text-[0.9375rem]">
                    <span className="text-[var(--color-ink-muted)]">{reason.label}</span>
                    {/*
                      Forced LTR: a signed number in an RTL paragraph is
                      reordered by the bidi algorithm, so "+25" renders as
                      "25+" and a penalty reads like a bonus.
                    */}
                    <span
                      dir="ltr"
                      className={cn(
                        'tabular font-medium',
                        reason.points > 0
                          ? 'text-[var(--color-status-won)]'
                          : 'text-[var(--color-status-lost)]',
                      )}
                    >
                      {reason.points > 0 ? `+${reason.points}` : reason.points}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </CardBody>
      </Card>

      <QualificationDrawer lead={lead} open={open} onClose={() => setOpen(false)} />
    </>
  )
}

/**
 * One modal, eight fields, one save. A rep on a call must not have to navigate
 * anywhere to record what they just heard.
 */
export function QualificationDrawer({
  lead,
  open,
  onClose,
}: {
  lead: Lead
  open: boolean
  onClose: () => void
}) {
  const { t } = useTranslation()
  const property = sees(useAuth((s) => s.user), 'field.property_type')
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const { data: options } = useQuery({
    queryKey: ['qualification-options'],
    queryFn: fetchQualificationOptions,
    staleTime: 60 * 60 * 1000,
  })

  const [form, setForm] = useState<QualificationInput>({})

  // Reset from the lead each time it opens, so a cancelled edit leaves nothing
  // behind and a lead updated elsewhere shows its current answers.
  useEffect(() => {
    if (open) {
      setForm({
        purchase_purpose: lead.purchase_purpose ?? '',
        budget_min: lead.budget_min,
        budget_max: lead.budget_max,
        payment_method: lead.payment_method ?? '',
        financing_status: lead.financing_status ?? '',
        preferred_property_type: lead.preferred_property_type ?? '',
        preferred_location: lead.preferred_location ?? '',
        purchase_timeline: lead.purchase_timeline ?? '',
        appointment_interest: lead.appointment_interest,
        transaction_type: lead.transaction_type ?? '',
        preferred_district: lead.preferred_district ?? '',
        preferred_unit_type: lead.preferred_unit_type ?? '',
        consent_note: lead.consent_note ?? '',
        bedrooms: lead.bedrooms ?? null,
        area_sqm: lead.area_sqm ?? null,
        nationality: lead.nationality ?? '',
        preferred_channel: lead.preferred_channel ?? '',
        reservation_intent: lead.reservation_intent ?? false,
      })
    }
  }, [open, lead])

  const save = useMutation({
    mutationFn: () =>
      saveQualification(lead.id, {
        ...form,
        purchase_purpose: form.purchase_purpose || null,
        payment_method: form.payment_method || null,
        financing_status: form.financing_status || null,
        purchase_timeline: form.purchase_timeline || null,
        preferred_property_type: form.preferred_property_type || null,
        preferred_location: form.preferred_location || null,
        transaction_type: form.transaction_type || null,
        preferred_district: form.preferred_district || null,
        preferred_unit_type: form.preferred_unit_type || null,
        consent_note: form.consent_note || null,
        nationality: form.nationality || null,
        preferred_channel: form.preferred_channel || null,
        bedrooms: form.bedrooms === null || form.bedrooms === undefined || form.bedrooms === ('' as unknown) ? null : Number(form.bedrooms),
        area_sqm: form.area_sqm === null || form.area_sqm === undefined || form.area_sqm === ('' as unknown) ? null : Number(form.area_sqm),
        budget_min: form.budget_min === null || form.budget_min === undefined ? null : Number(form.budget_min),
        budget_max: form.budget_max === null || form.budget_max === undefined ? null : Number(form.budget_max),
      }),
    onSuccess: (result) => {
      onClose()
      void queryClient.invalidateQueries({ queryKey: ['lead', lead.id] })
      void queryClient.invalidateQueries({ queryKey: ['lead-score', lead.id] })

      // Say what changed, not just that something was saved: the score moving
      // is the reason to fill the form in at all.
      toast(
        result.changed.score
          ? t('qualification.scoreChanged', { score: result.scoring.score })
          : t('qualification.saved'),
        'success',
      )
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const field = (name: keyof QualificationInput) => ({
    value: (form[name] ?? '') as string,
    onChange: (e: { target: { value: string } }) => setForm((p) => ({ ...p, [name]: e.target.value })),
  })

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={t('qualification.title')}
      description={t('qualification.subtitle')}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button>
          <Button onClick={() => save.mutate()} loading={save.isPending} data-testid="qualify-save">
            {t('common.save')}
          </Button>
        </>
      }
    >
      <div className="space-y-4" data-testid="qualification-form">
        <div className="grid gap-4 sm:grid-cols-2">
          <Pick label={t('qualification.purpose')} testId="q-purpose" value={field('purchase_purpose').value} onChange={(v) => field('purchase_purpose').onChange({ target: { value: v } })} options={[{ key: '', label: t('common.none') }, ...(options?.purchase_purpose ?? []).map((o) => ({ key: o.value, label: o.label }))]} />

          <Pick label={t('qualification.timeline')} testId="q-timeline" value={field('purchase_timeline').value} onChange={(v) => field('purchase_timeline').onChange({ target: { value: v } })} options={[{ key: '', label: t('common.none') }, ...(options?.purchase_timeline ?? []).map((o) => ({ key: o.value, label: o.label }))]} />
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            type="number"
            inputMode="numeric"
            label={`${t('qualification.budget')} — ${t('qualification.budgetFrom')}`}
            value={form.budget_min ?? ''}
            data-testid="q-budget-min"
            onChange={(e) => setForm((p) => ({ ...p, budget_min: e.target.value === '' ? null : Number(e.target.value) }))}
          />
          <Input
            type="number"
            inputMode="numeric"
            label={`${t('qualification.budget')} — ${t('qualification.budgetTo')}`}
            value={form.budget_max ?? ''}
            data-testid="q-budget-max"
            onChange={(e) => setForm((p) => ({ ...p, budget_max: e.target.value === '' ? null : Number(e.target.value) }))}
          />
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <Pick label={t('qualification.paymentMethod')} testId="q-payment" value={field('payment_method').value} onChange={(v) => field('payment_method').onChange({ target: { value: v } })} options={[{ key: '', label: t('common.none') }, ...(options?.payment_method ?? []).map((o) => ({ key: o.value, label: o.label }))]} />

          {property && <Pick label={t('qualification.financingStatus')} testId="q-financing" value={field('financing_status').value} onChange={(v) => field('financing_status').onChange({ target: { value: v } })} options={[{ key: '', label: t('common.none') }, ...(options?.financing_status ?? []).map((o) => ({ key: o.value, label: o.label }))]} />}
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          {property && <Input label={t('qualification.propertyType')} data-testid="q-property-type" {...field('preferred_property_type')} />}
          <Input label={t('qualification.location')} data-testid="q-location" {...field('preferred_location')} />
        </div>

        {/* The real estate facts: what they want to do, where, how big, and how to reach them. */}
        {property && <div className="grid gap-4 sm:grid-cols-2" data-testid="q-realestate">
          <Pick label={t('qualification.transaction')} testId="q-transaction" value={field('transaction_type').value} onChange={(v) => field('transaction_type').onChange({ target: { value: v } })} options={[{ key: '', label: t('qualification.appointmentUnknown') }, ...(options?.transaction_type ?? []).map((o) => ({ key: o.value, label: o.label }))]} />
          <Input label={t('qualification.district')} data-testid="q-district" {...field('preferred_district')} />
          <Input label={t('qualification.unitType')} hint={t('common.optional')} data-testid="q-unit-type" {...field('preferred_unit_type')} />
          <Input label={t('qualification.consentNote')} hint={t('common.optional')} data-testid="q-consent" {...field('consent_note')} />
          <Input label={t('qualification.bedrooms')} type="number" dir="ltr" data-testid="q-bedrooms" {...field('bedrooms')} />
          <Input label={t('qualification.area')} type="number" dir="ltr" data-testid="q-area" {...field('area_sqm')} />
          <Input label={t('qualification.nationality')} data-testid="q-nationality" {...field('nationality')} />
          <Pick label={t('qualification.channel')} testId="q-channel" value={field('preferred_channel').value} onChange={(v) => field('preferred_channel').onChange({ target: { value: v } })} options={[{ key: '', label: t('qualification.appointmentUnknown') }, ...(options?.preferred_channel ?? []).map((o) => ({ key: o.value, label: o.label }))]} />
        </div>}

        {property && <Pick
          label={t('qualification.reservationIntent')}
          testId="q-reservation"
          value={form.reservation_intent ? '1' : '0'}
          onChange={(v) => setForm((p) => ({ ...p, reservation_intent: v === '1' }))}
          options={[{ key: '0', label: t('qualification.appointmentNo') }, { key: '1', label: t('qualification.appointmentYes') }]}
        />}

        <Pick
          label={t('qualification.appointmentInterest')}
          testId="q-appointment"
          value={form.appointment_interest === null || form.appointment_interest === undefined ? '' : form.appointment_interest ? '1' : '0'}
          onChange={(v) => setForm((p) => ({ ...p, appointment_interest: v === '' ? null : v === '1' }))}
          options={[{ key: '', label: t('qualification.appointmentUnknown') }, { key: '1', label: t('qualification.appointmentYes') }, { key: '0', label: t('qualification.appointmentNo') }]}
        />
      </div>
    </Modal>
  )
}
