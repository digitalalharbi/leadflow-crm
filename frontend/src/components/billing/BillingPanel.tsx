import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Badge, BoardCard, BoardGrid, Card, CardBody, CardHeader, ErrorState, Skeleton } from '@/components/ui'
import { apiGet } from '@/lib/api'
import { formatCurrency, formatDate, formatNumber } from '@/lib/format'
import { useAuth } from '@/stores/auth'
import type { Feature, Subscription, UsageMeter } from '@/types/api'

interface Invoice {
  id: string
  number: string
  amount: string
  currency: string
  period_start: string | null
  period_end: string | null
  status: 'draft' | 'issued' | 'paid' | 'void'
  issued_at: string | null
  paid_at: string | null
}

interface CataloguePlan {
  id: string
  key: string
  name: string
  description: string | null
  price_monthly: string | null
  price_yearly: string | null
  currency: string
  included_seats: number
  features: Feature[]
  is_priced: boolean
}

interface BillingPayload {
  subscription: Subscription & { billing_cycle: string; extra_seats: number; addons: Feature[] }
  invoices: Invoice[]
  plans: CataloguePlan[]
}

const STATUS_TONE: Record<string, 'success' | 'info' | 'warning' | 'danger' | 'neutral'> = {
  active: 'success', trialing: 'info', past_due: 'warning', suspended: 'danger', cancelled: 'danger',
  trial_expired: 'danger', expired: 'danger', disabled: 'danger',
}

/**
 * The company's subscription, read from the server: the plan, the lifecycle, usage against every limit, what the plan
 * includes, and the invoices. Read-only — the plan is changed by the platform (or a payment provider, once wired).
 * Everyone but the admin sees the plan line and nothing about money.
 */
export function BillingPanel() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const session = useAuth((s) => s.subscription)
  const isAdmin = user?.role === 'admin'

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['billing'],
    queryFn: () => apiGet<BillingPayload>('/billing'),
    enabled: isAdmin,
  })

  if (!isAdmin) {
    return (
      <Card data-testid="billing-panel">
        <CardHeader title={t('billing.title')} />
        <CardBody className="space-y-3">
          <Line label={t('billing.plan')} value={session?.plan?.name ?? t('billing.noPlan')} />
          {session && <Line label={t('common.status')} value={<Badge tone={STATUS_TONE[session.state] ?? 'neutral'}>{t(`billing.state.${session.state}`)}</Badge>} />}
          <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{t('billing.adminOnly')}</p>
        </CardBody>
      </Card>
    )
  }

  if (isLoading) return <Skeleton className="h-64" />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const sub = data.subscription
  const lang = i18n.language

  const TONE_OF = { success: 'good', info: 'brand', warning: 'warn', danger: 'bad', neutral: 'neutral' } as const
  const stateTone = TONE_OF[STATUS_TONE[sub.state] ?? 'neutral']
  const renewal = sub.trial_ends_at && sub.status === 'trialing' ? [t('billing.trialEnds'), formatDate(sub.trial_ends_at, lang)] : sub.subscription_ends_at && sub.status !== 'trialing' ? [t('billing.renews'), formatDate(sub.subscription_ends_at, lang)] : null

  return (
    <div className="space-y-4" data-testid="billing-panel">
      <BoardGrid fill min="16rem">
        <BoardCard
          testId="billing-plan"
          tone={stateTone}
          title={sub.plan?.name ?? t('billing.noPlan')}
          subtitle={t(`billing.cycles.${sub.billing_cycle}`, { defaultValue: sub.billing_cycle })}
          badge={<Badge testId="billing-state" tone={STATUS_TONE[sub.state] ?? 'neutral'}>{t(`billing.state.${sub.state}`)}</Badge>}
          what={renewal ? `${renewal[0]}: ${renewal[1]}` : undefined}
          meta={t('billing.readOnly')}
        />
        {sub.usage && (Object.entries(sub.usage) as [keyof NonNullable<Subscription['usage']>, UsageMeter][]).map(([key, meter]) => (
          <BoardCard
            key={key}
            testId={`usage-${key}`}
            attrs={{ 'data-alert': String(meter.alert), 'data-over': String(meter.over) }}
            tone={meter.over ? 'bad' : meter.alert ? 'warn' : 'good'}
            title={t(`billing.meters.${key}`)}
            figure={<span dir="ltr">{formatNumber(meter.used, lang)} / {meter.limit === null ? t('billing.unlimited') : formatNumber(meter.limit, lang)}</span>}
            share={meter.limit ? (meter.used / meter.limit) * 100 : null}
          />
        ))}
      </BoardGrid>

      <section className="space-y-2">
        <h3 className="t-small font-semibold">{t('billing.included')}</h3>
        <ul className="flex flex-wrap gap-1.5" data-testid="billing-features">
          {(Object.keys(FEATURE_ORDER) as Feature[]).map((feature) => {
            const on = sub.features.includes(feature)

            return (
              <li key={feature} data-feature={feature} data-on={on} className={on ? 'rounded-full bg-[var(--brand-soft)] px-3 py-1 text-[0.875rem] font-semibold text-[var(--brand)]' : 'rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.875rem] text-[var(--color-ink-subtle)] line-through decoration-1'}>
                {on ? '✓ ' : '— '}{t(`billing.features.${feature}`)}
              </li>
            )
          })}
        </ul>
      </section>

      <section className="space-y-2">
        <h3 className="t-small font-semibold">{t('billing.invoices')}</h3>
        {data.invoices.length === 0 ? (
          <p className="text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="billing-no-invoices">{t('billing.noInvoices')}</p>
        ) : (
          <BoardGrid as="ul" fill min="16rem" testId="billing-invoices">
            {data.invoices.map((invoice) => (
              <BoardCard
                key={invoice.id}
                as="li"
                testId={`invoice-${invoice.id}`}
                tone={invoice.status === 'paid' ? 'good' : invoice.status === 'void' ? 'neutral' : 'brand'}
                title={invoice.number}
                subtitle={invoice.period_start ? `${formatDate(invoice.period_start, lang)} – ${formatDate(invoice.period_end, lang)}` : undefined}
                figure={formatCurrency(Number(invoice.amount), invoice.currency, lang)}
                badge={<Badge tone={invoice.status === 'paid' ? 'success' : invoice.status === 'void' ? 'neutral' : 'info'}>{t(`billing.invoiceStatus.${invoice.status}`)}</Badge>}
              />
            ))}
          </BoardGrid>
        )}
      </section>

      <section className="space-y-2">
        <h3 className="t-small font-semibold">{t('billing.plans')}</h3>
        <BoardGrid fill min="16rem">
          {data.plans.map((plan) => (
            <BoardCard
              key={plan.id}
              testId={`catalogue-${plan.key}`}
              attrs={{ 'data-current': String(sub.plan?.key === plan.key) }}
              active={sub.plan?.key === plan.key}
              tone={sub.plan?.key === plan.key ? 'good' : 'neutral'}
              title={plan.name}
              subtitle={t('billing.seatsIncluded', { count: plan.included_seats })}
              badge={sub.plan?.key === plan.key ? <Badge tone="success">{t('billing.current')}</Badge> : undefined}
              figure={plan.is_priced && plan.price_monthly !== null
                ? t('billing.perMonth', { price: formatCurrency(Number(plan.price_monthly), plan.currency, lang) })
                : t('billing.priceOnRequest')}
            />
          ))}
        </BoardGrid>
      </section>
    </div>
  )
}

const FEATURE_ORDER: Record<Feature, true> = {
  tracking_hub: true, advanced_forms: true, automations: true, attribution: true, exports: true,
  api: true, advanced_reports: true, whatsapp: true, custom_branding: true, multiple_projects: true,
}

function Line({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 text-[1rem]">
      <span className="text-[var(--color-ink-muted)]">{label}</span>
      <span className="font-medium">{value}</span>
    </div>
  )
}
