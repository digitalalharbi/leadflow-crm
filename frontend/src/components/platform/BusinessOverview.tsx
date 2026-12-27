import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { ArrowUpRight, Banknote, Gauge, Users } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ErrorState, MetricStrip, SkeletonCards } from '@/components/ui'
import { OptionChips, RankedRingBoard, type RankedRow } from '@/components/boards'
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
  const [deck, setDeck] = useState<'states' | 'plans'>('states')
  const [allAlerts, setAllAlerts] = useState(false)
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-dashboard'],
    queryFn: () => apiGet<Dashboard>('/super-admin/dashboard'),
  })

  if (isLoading) return <SkeletonCards count={4} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const money = (values: Record<string, number> | null) =>
    values ? Object.entries(values).map(([currency, amount]) => formatCurrency(amount, currency, lang)).join(' + ') : '—'

  const companyRows: RankedRow[] = STATE_KEYS
    .map((key) => ({ key, label: t(`billing.state.${key}`), color: STATE_COLOR[key], values: { companies: data.companies[key] } as Record<string, number | null>, href: `/platform?status=${key}` }))
    .filter((row) => (row.values.companies ?? 0) > 0)

  const planRows: RankedRow[] = data.plans.map((plan, index) => ({
    key: plan.key, label: plan.name, color: PLAN_COLORS[index % PLAN_COLORS.length], values: { companies: plan.count }, href: `/platform?plan=${plan.key}`,
  }))

  const metrics = [{ key: 'companies', label: t('platformAdmin.kpi.companies'), format: (v: number) => formatNumber(v, lang) }]
  // Every pill opens what it counts: the companies created in the last 30 days, and the plans where the prices are set.
  const pills: Array<{ key: string; icon: typeof Users; label: string; value: string; to: string }> = [
    { key: 'new', icon: ArrowUpRight, label: t('platformAdmin.kpi.new30'), value: formatNumber(data.companies.new_last_30_days, lang), to: '/platform?new=1' },
    ...(compact ? [] : [{ key: 'mrr', icon: Banknote, label: t('platformAdmin.mrr'), value: money(data.revenue.mrr), to: '/platform/plans' }]),
  ]

  return (
    <div className="space-y-3" data-testid="business-overview">
      <MetricStrip testId="biz-pills" items={pills.map(({ key, label, value, to }) => ({ key, label, value, href: to }))} />

      <OptionChips
        label={t('platformAdmin.kpi.companies')}
        testId="biz-deck"
        className="lg:hidden"
        value={deck}
        onChange={(k) => setDeck(k as 'states' | 'plans')}
        options={[{ key: 'states', label: t('platformAdmin.kpi.companies') }, { key: 'plans', label: t('platformAdmin.planDistribution') }]}
      />
      <div className="grid min-w-0 gap-3 lg:grid-cols-2">
        <section className={cn('min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]', deck !== 'states' && 'max-lg:hidden')} data-testid="biz-states">
          <h3 className="mb-2 text-[1rem] font-bold">{t('platformAdmin.kpi.companies')}</h3>
          <RankedRingBoard rows={companyRows} metrics={metrics} testId="biz-states-board" />
        </section>
        <section className={cn('min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]', deck !== 'plans' && 'max-lg:hidden')} data-testid="biz-plans">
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
          {data.usage_alerts.map((alert, index) => {
            const state: ConnState = alert.over ? 'error' : 'reconnect'

            return (
              <StateFlowCard
                key={`${alert.tenant}-${alert.meter}`}
                className={!allAlerts && index >= 1 ? 'max-sm:!hidden' : undefined}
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
      {!allAlerts && data.usage_alerts.length > 1 && (
        <button type="button" onClick={() => setAllAlerts(true)} className="pressable min-h-11 w-full rounded-[var(--radius-control)] border border-[var(--color-line)] text-[0.875rem] font-semibold text-[var(--brand)] sm:hidden" data-testid="biz-alerts-more">
          {t('boards.more', { count: data.usage_alerts.length - 1 })}
        </button>
      )}
    </div>
  )
}
