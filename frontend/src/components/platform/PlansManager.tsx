import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Building2, Plus, Tag, Users } from 'lucide-react'
import { Button, CompactList, CompactRow, DetailSheet, ErrorState, Input, MetricPill, Sheet, SkeletonCards } from '@/components/ui'
import { OptionChips } from '@/components/boards'
import { cn } from '@/lib/cn'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import { formatCurrency, formatNumber } from '@/lib/format'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import type { Feature } from '@/types/api'
import { ALL_FEATURES, LIMIT_KEYS, type PlatformPlan } from './types'

const BLANK: Partial<PlatformPlan> = { key: '', name: '', included_seats: 3, currency: 'SAR', features: [], limits: { projects: null, leads_per_month: null, storage_mb: null }, is_active: true }

/**
 * The catalogue. Everything about a plan — price, seats, limits, features — is edited here, never in code; a plan in
 * use is retired (inactive), not deleted. A plan without a price is shown as such, and revenue built on it reads N/A.
 */
export function PlansManager() {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const [editing, setEditing] = useState<Partial<PlatformPlan> | null>(null)
  const [detail, setDetail] = useState<PlatformPlan | null>(null)
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-plans'],
    queryFn: () => apiGet<{ plans: PlatformPlan[] }>('/super-admin/plans'),
  })

  if (isLoading) return <SkeletonCards count={4} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  return (
    <div className="space-y-3" data-testid="plans-manager">
      <div className="flex justify-end">
        <Button icon={<Plus className="size-4" />} onClick={() => setEditing({ ...BLANK })} data-testid="plan-new">{t('platformAdmin.newPlan')}</Button>
      </div>
      <CompactList testId="plans-grid">
        {data.plans.map((plan) => {
          const priced = plan.price_monthly !== null
          const used = plan.tenants_count ?? 0
          const decision = !plan.is_active ? t('platformAdmin.retired') : priced ? (plan.features.map((f) => t(`billing.features.${f}`)).join('، ') || t('platformAdmin.coreOnly')) : t('platformAdmin.notPriced')
          return (
            <CompactRow
              key={plan.id}
              testId={`plan-${plan.key}`}
              tone={!plan.is_active ? 'neutral' : priced ? 'good' : 'warn'}
              mark={decision}
              icon={Tag}
              title={plan.name}
              subtitle={`${formatNumber(used, lang)} ${t('platformAdmin.plansBoard.companies')} · ${decision}`}
              figure={priced ? formatCurrency(Number(plan.price_monthly), plan.currency, lang) : '—'}
              onOpen={() => setDetail(plan)}
              action={<Button size="sm" variant="ghost" onClick={() => setEditing(plan)} data-testid={`plan-edit-${plan.key}`}>{t('common.edit')}</Button>}
            />
          )
        })}
      </CompactList>
      <DetailSheet open={detail !== null} onClose={() => setDetail(null)} title={detail?.name ?? ''} testId="plan-detail" actions={detail ? <Button size="sm" onClick={() => { setEditing(detail); setDetail(null) }}>{t('common.edit')}</Button> : undefined}>
        {detail && (
          <span className="flex flex-wrap gap-1">
            <MetricPill icon={Users} label={t('platformAdmin.plansBoard.seats')} value={detail.max_seats ? `${detail.included_seats}/${detail.max_seats}` : detail.included_seats} />
            <MetricPill icon={Building2} label={t('platformAdmin.plansBoard.companies')} value={formatNumber(detail.tenants_count ?? 0, lang)} />
            {LIMIT_KEYS.map((key) => (
              <MetricPill key={key} label={t(`billing.meters.${key}`)} value={detail.limits[key] === null ? t('billing.unlimited') : formatNumber(detail.limits[key] as number, lang)} />
            ))}
          </span>
        )}
      </DetailSheet>
      {editing && <PlanEditor plan={editing} onClose={() => setEditing(null)} />}
    </div>
  )
}

const num = (v: string) => (v === '' ? null : Number(v))

function PlanEditor({ plan, onClose }: { plan: Partial<PlatformPlan>; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [form, setForm] = useState({
    key: plan.key ?? '', name: plan.name ?? '', description: plan.description ?? '',
    price_monthly: plan.price_monthly ?? '', price_yearly: plan.price_yearly ?? '', extra_seat_price: plan.extra_seat_price ?? '',
    currency: plan.currency ?? 'SAR', included_seats: String(plan.included_seats ?? 3), max_seats: plan.max_seats ? String(plan.max_seats) : '',
    is_active: plan.is_active ?? true,
  })
  const [limits, setLimits] = useState<Record<string, string>>(Object.fromEntries(LIMIT_KEYS.map((k) => [k, plan.limits?.[k] === null || plan.limits?.[k] === undefined ? '' : String(plan.limits[k])])))
  const [features, setFeatures] = useState<Feature[]>(plan.features ?? [])

  const save = useMutation({
    mutationFn: () => {
      const body = {
        ...form,
        description: form.description || null,
        price_monthly: num(String(form.price_monthly)), price_yearly: num(String(form.price_yearly)), extra_seat_price: num(String(form.extra_seat_price)),
        included_seats: Number(form.included_seats), max_seats: num(form.max_seats),
        limits: Object.fromEntries(LIMIT_KEYS.map((k) => [k, num(limits[k])])),
        features,
      }
      return plan.id ? apiPatch(`/super-admin/plans/${plan.id}`, body) : apiPost('/super-admin/plans', body)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['platform-plans'] })
      void queryClient.invalidateQueries({ queryKey: ['platform-dashboard'] })
      toast(t('settings.saved'), 'success')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const changes: string[] = []
  if (plan.id) {
    if (String(plan.price_monthly ?? '') !== String(form.price_monthly)) changes.push(t('platformAdmin.plansBoard.priceChange', { from: plan.price_monthly ?? '—', to: String(form.price_monthly) || '—' }))
    if ((plan.is_active ?? true) !== form.is_active) changes.push(form.is_active ? t('platformAdmin.plansBoard.offeredAgain') : t('platformAdmin.plansBoard.retiring'))
    if (String(plan.included_seats ?? '') !== form.included_seats) changes.push(t('platformAdmin.plansBoard.seatChange', { from: plan.included_seats, to: form.included_seats }))
  }
  const affected = plan.id ? (plan.tenants_count ?? 0) : 0

  const field = (key: keyof typeof form, label: string, extra: Record<string, unknown> = {}) => (
    <Input label={label} value={String(form[key])} onChange={(e) => setForm((c) => ({ ...c, [key]: e.target.value }))} {...extra} />
  )

  return (
    <Sheet
      open
      onClose={onClose}
      title={plan.id ? t('platformAdmin.editPlan', { name: plan.name }) : t('platformAdmin.newPlan')}
      onDone={() => save.mutate()}
      doneLabel={t('common.save')}
      busy={save.isPending}
      canAdvance={form.name.trim() !== '' && form.key.trim() !== ''}
      testId="plan-sheet"
      steps={[
        { key: 'basics', title: t('platformAdmin.plansBoard.stepBasics'), body: (
          <div className="space-y-3">
            <div className="grid gap-3 sm:grid-cols-2">
              {field('name', t('platformAdmin.planName'), { 'data-testid': 'plan-name' })}
              {field('key', t('platformAdmin.planKey'), { dir: 'ltr', disabled: Boolean(plan.id), 'data-testid': 'plan-key' })}
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              {field('price_monthly', t('platformAdmin.priceMonthly'), { type: 'number', min: 0, 'data-testid': 'plan-price' })}
              {field('price_yearly', t('platformAdmin.priceYearly'), { type: 'number', min: 0 })}
              {field('extra_seat_price', t('platformAdmin.seatPrice'), { type: 'number', min: 0 })}
              {field('currency', t('settings.currency'), { dir: 'ltr', maxLength: 3 })}
            </div>
          </div>
        ) },
        { key: 'limits', title: t('platformAdmin.plansBoard.stepLimits'), body: (
          <div className="space-y-3">
            <div className="grid gap-3 sm:grid-cols-2">
              {field('included_seats', t('platformAdmin.includedSeats'), { type: 'number', min: 1 })}
              {field('max_seats', t('platformAdmin.maxSeatsLabel'), { type: 'number', min: 1, hint: t('platformAdmin.blankUnlimited') })}
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
              {LIMIT_KEYS.map((key) => (
                <Input key={key} type="number" min={0} label={t(`billing.meters.${key}`)} hint={t('platformAdmin.blankUnlimited')} value={limits[key]} onChange={(e) => setLimits((c) => ({ ...c, [key]: e.target.value }))} />
              ))}
            </div>
          </div>
        ) },
        { key: 'features', title: t('platformAdmin.plansBoard.stepFeatures'), body: (
          <div className="space-y-3">
            <div role="group" aria-label={t('billing.included')} data-testid="plan-features" className="flex flex-wrap gap-1">
              {ALL_FEATURES.map((f) => {
                const on = features.includes(f)
                return (
                  <button key={f} type="button" aria-pressed={on} data-testid={`plan-feature-${f}`} onClick={() => setFeatures((c) => (on ? c.filter((x) => x !== f) : [...c, f]))}
                    className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                    {t(`billing.features.${f}`)}
                  </button>
                )
              })}
            </div>
            <OptionChips
              label={t('platformAdmin.offered')}
              testId="plan-offered"
              value={form.is_active ? 'on' : 'off'}
              options={[{ key: 'on', label: t('platformAdmin.offered') }, { key: 'off', label: t('platformAdmin.retired') }]}
              onChange={(next) => setForm((c) => ({ ...c, is_active: next !== 'off' }))}
            />
          </div>
        ) },
        { key: 'confirm', title: t('platformAdmin.plansBoard.stepConfirm'), body: (
          <div className="space-y-2" data-testid="plan-confirm">
            <p className="text-[0.9375rem] font-semibold">{affected > 0 ? t('platformAdmin.plansBoard.affects', { count: affected }) : t('platformAdmin.plansBoard.affectsNone')}</p>
            <ul className="space-y-1 text-[0.875rem]">{(changes.length ? changes : [t('platformAdmin.plansBoard.noChange')]).map((line) => <li key={line}>{line}</li>)}</ul>
            <p className="t-caption">{t('platformAdmin.plansBoard.audited')}</p>
          </div>
        ) },
      ]}
    />
  )
}
