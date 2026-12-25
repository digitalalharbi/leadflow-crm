import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { ArrowUpRight, Banknote, Gauge, Receipt, Users } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ErrorState, SkeletonCards } from '@/components/ui'
import { RankedRingBoard, type RankedRow } from '@/components/boards'
import { StateFlowCard } from '@/components/status'
import type { ConnState } from '@/features/connState'
import { apiGet } from '@/lib/api'
import { cn } from '@/lib/cn'
import { formatCurrency, formatNumber } from '@/lib/format'

interface Dashboard {
  companies: Record<'total' | 'trialing' | 'active' | 'past_due' | 'suspended' | 'cancelled' | 'expired' | 'disabled' | 'new_last_30_days' | 'trials_ending_7_days', number>
  seats: { active: number }
  usage: { leads_last_30_days: number; leads_total: number }
  plans: Array<{ key: string; name: string; count: number; is_priced: boolean }>
  revenue: {
    mrr: Record<string, number> | null
    paying_companies: number
    paying_unpriced: number
    invoices_paid_30_days: Record<string, number> | null
  }
  usage_alerts: Array<{ tenant: string; name: string; meter: string; used: number; limit: number | null; over: boolean }>
}

const STATE_COLOR: Record<string, string> = {
  active: 'var(--color-success)',
  trialing: 'var(--color-info)',
  past_due: 'var(--color-warning)',
  suspended: 'var(--color-danger)',
  expired: 'var(--color-danger)',
  cancelled: 'var(--color-ink-subtle)',
  disabled: 'var(--color-border-strong)',
}

const STATE_KEYS = ['active', 'trialing', 'past_due', 'suspended', 'expired', 'cancelled', 'disabled'] as const
const PLAN_COLORS = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--chart-6)']

/**
 * The platform owner's business on one board: companies by state and plans by size as two ring boards, the money as
 * three pills, and every company over a limit as a card that says what happened and what it needs. Every figure is
 * counted; money reads "not configured", never zero, until prices or invoices exist.
 */
export function BusinessOverview({ compact = false }: { compact?: boolean }) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-dashboard'],
    queryFn: () => apiGet<Dashboard>('/super-admin/dashboard'),
  })

  if (isLoading) return <SkeletonCards count={4} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const money = (values: Record<string, number> | null) =>
    values ? Object.entries(values).map(([currency, amount]) => formatCurrency(amount, currency, lang)).join(' + ') : '—'

  const companyRows: RankedRow[] = STATE_KEYS
    .map((key) => ({ key, label: t(`billing.state.${key}`), color: STATE_COLOR[key], values: { companies: data.companies[key] } as Record<string, number | null> }))
    .filter((row) => (row.values.companies ?? 0) > 0)

  const planRows: RankedRow[] = data.plans.map((plan, index) => ({
    key: plan.key, label: plan.name, color: PLAN_COLORS[index % PLAN_COLORS.length], values: { companies: plan.count },
  }))

  const metrics = [{ key: 'companies', label: t('platformAdmin.kpi.companies'), format: (v: number) => formatNumber(v, lang) }]
  const pills: Array<{ key: string; icon: typeof Users; label: string; value: string; tone?: string }> = [
    { key: 'seats', icon: Users, label: t('platformAdmin.kpi.activeSeats'), value: formatNumber(data.seats.active, lang) },
    { key: 'new', icon: ArrowUpRight, label: t('platformAdmin.kpi.new30'), value: formatNumber(data.companies.new_last_30_days, lang) },
    { key: 'leads', icon: Gauge, label: t('platformAdmin.leads30Short'), value: formatNumber(data.usage.leads_last_30_days, lang) },
    ...(compact ? [] : [
      { key: 'mrr', icon: Banknote, label: t('platformAdmin.mrr'), value: money(data.revenue.mrr) },
      { key: 'paid', icon: Receipt, label: t('platformAdmin.paid30'), value: money(data.revenue.invoices_paid_30_days) },
    ]),
  ]

  return (
    <div className="space-y-3" data-testid="business-overview">
      <div className="flex min-w-0 flex-wrap gap-2" data-testid="biz-pills">
        {pills.map(({ key, icon: Icon, label, value }) => (
          <div key={key} className="flex min-w-36 flex-1 items-center gap-2.5 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2.5 shadow-[var(--shadow-card)]">
            <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[var(--brand)]"><Icon className="size-4" aria-hidden /></span>
            <div className="min-w-0">
              <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={label}>{label}</p>
              <p className="truncate text-[1.125rem] font-bold tabular-nums" dir="ltr" title={value} data-testid={`biz-${key}`}>{value}</p>
            </div>
          </div>
        ))}
      </div>

      <div className="grid min-w-0 gap-3 lg:grid-cols-2">
        <section className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="biz-states">
          <h3 className="mb-2 text-[1rem] font-bold">{t('platformAdmin.kpi.companies')}</h3>
          <RankedRingBoard rows={companyRows} metrics={metrics} testId="biz-states-board" />
        </section>
        <section className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="biz-plans">
          <h3 className="mb-2 text-[1rem] font-bold">{t('platformAdmin.planDistribution')}</h3>
          <RankedRingBoard rows={planRows} metrics={metrics} testId="biz-plans-board" />
        </section>
      </div>

      {data.revenue.paying_unpriced > 0 && !compact && (
        <StateFlowCard
          state="awaiting_credentials"
          mark={<Banknote className="size-5 text-[var(--color-warning)]" aria-hidden />}
          title={t('platformAdmin.mrr')}
          happened={{ text: t('platformAdmin.unpricedWarning', { count: data.revenue.paying_unpriced }) }}
          required={{ text: t('platformAdmin.setPrices') }}
          foot={<Link to="/platform/plans" className="pressable rounded-full bg-[var(--brand)] px-3 py-1 text-[0.8125rem] font-bold text-[var(--brand-ink)]">{t('platformAdmin.sections.plans')}</Link>}
          testId="biz-unpriced"
        />
      )}

      {data.usage_alerts.length > 0 && (
        <ul className={cn('grid min-w-0 gap-3', data.usage_alerts.length > 1 && 'lg:grid-cols-2')} data-testid="biz-alerts">
          {data.usage_alerts.map((alert) => {
            const state: ConnState = alert.over ? 'error' : 'reconnect'

            return (
              <StateFlowCard
                key={`${alert.tenant}-${alert.meter}`}
                state={state}
                mark={<span className="grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[0.875rem] font-bold">{alert.name.slice(0, 1)}</span>}
                title={alert.name}
                subtitle={t(`billing.meters.${alert.meter}`)}
                happened={{ icon: Gauge, text: t(`billing.meters.${alert.meter}`), value: `${formatNumber(alert.used, lang)} / ${alert.limit === null ? '∞' : formatNumber(alert.limit, lang)}` }}
                required={{ text: t(alert.over ? 'platformAdmin.usageOver' : 'platformAdmin.usageNear') }}
                foot={<Link to={`/platform/companies/${alert.tenant}`} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-bold" data-testid={`biz-alert-open-${alert.tenant}`}>{t('platformAdmin.openCompany')}</Link>}
              />
            )
          })}
        </ul>
      )}
    </div>
  )
}
