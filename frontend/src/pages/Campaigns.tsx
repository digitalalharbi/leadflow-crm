import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  AlertTriangle, BadgeDollarSign, Ban, CircleDollarSign, Megaphone, RefreshCw, Images, Rocket, Scale, Target, TrendingUp, Users,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Gate } from '@/components/access/Gate'
import { sees } from '@/lib/permissions'
import { useAuth } from '@/stores/auth'
import { Button, CompactList, CompactRow, Card, CardBody, EmptyState, ErrorState, PageHeader, Skeleton, Tabs } from '@/components/ui'
import { AreaTrend } from '@/components/visual'
import { FunnelBoard } from '@/components/boards/FunnelBoard'
import { TONE_COLOR, TONE_TINT } from '@/components/visual/tones'
import { platformColor } from '@/components/charts'
import { OptionChips } from '@/components/boards/FilterChips'
import { RankedRingBoard } from '@/components/boards/RankedRingBoard'
import { CampaignCard } from '@/components/campaigns/CampaignCard'
import { OperationsPanel } from '@/components/campaigns/OperationsPanel'
import { SourceLevelBoard } from '@/components/sources/SourceLevelBoard'
import { RevenuePanel } from '@/components/campaigns/RevenuePanel'
import { ProposalInbox } from '@/components/campaigns/ProposalInbox'
import { AgentsPanel } from '@/components/campaigns/AgentsPanel'
import { ClientRulesDrawer } from '@/components/campaigns/ClientRulesDrawer'
import {
  campaignInsights, platformHealth, type PlatformState, spendTrend, syncCampaigns, useCampaignPlatforms, useCampaigns, type CampaignsData, type Insight, type InsightKey,
} from '@/features/campaigns'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { percentOf } from '@/components/boards/boardMath'

const INSIGHT_ICON: Record<InsightKey, LucideIcon> = {
  no_qualified: Ban,
  forms_not_customers: AlertTriangle,
  costly_lead: CircleDollarSign,
  scale: Rocket,
  unpriced: BadgeDollarSign,
}

/**
 * The campaign command center.
 *
 * What is happening (cost, leads, quality, return), what needs attention (the
 * campaigns buying forms rather than customers), and what to do next — before a
 * single campaign is opened. Campaigns are cards, not rows: each card's bar says
 * how much of what it bought was real.
 */
export function CampaignsPage() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [days, setDays] = useState(30)
  const [platform, setPlatform] = useState('')
  const [rulesOpen, setRulesOpen] = useState(false)
  const [tab, setTab] = useState<'overview' | 'operations' | 'revenue'>('overview')

  const { data, isLoading, isError, error, refetch } = useCampaigns(days, platform)
  const platforms = useCampaignPlatforms()

  const sync = useMutation({
    mutationFn: syncCampaigns,
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: ['campaigns'] })
      void queryClient.invalidateQueries({ queryKey: ['campaign-platforms'] })
      toast(result.errors.length > 0 ? result.errors[0].message : t('campaigns.synced', { count: result.campaigns }), result.errors.length > 0 ? 'error' : 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const currency = data?.currency ?? 'SAR'
  const money = (value: number | null | undefined) => formatMoneyCompact(value ?? null, currency, i18n.language)
  const health = (p: PlatformState) => platformHealth(p)
  const anyConnected = platforms.data?.platforms.some((p) => p.connected) ?? false

  return (
    <>
      <PageHeader
        title={t('campaigns.title')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <OptionChips label={t('common.date')} value={String(days)} onChange={(k) => setDays(Number(k))} testId="campaigns-range"
              options={[7, 30, 90].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))} />
            <Link to="/creatives" data-testid="open-creatives">
              <Button variant="outline" icon={<Images className="size-4" />}>{t('creatives.title')}</Button>
            </Link>
            <Button variant="ghost" icon={<Scale className="size-4" />} onClick={() => setRulesOpen(true)} data-testid="open-client-rules">
              {t('rules.open')}
            </Button>
            {anyConnected && (
              <Button variant="outline" icon={<RefreshCw className="size-4" />} loading={sync.isPending} onClick={() => sync.mutate()} data-testid="campaigns-sync">
                {t('campaigns.sync')}
              </Button>
            )}
          </div>
        }
      />

      {/* Which platforms are wired, honestly: built and connected, built and waiting, or not built yet. */}
      <div className="mb-3 flex flex-wrap items-center gap-2" data-testid="platform-strip" role="group" aria-label={t('leads.platform')}>
        <button
          type="button"
          aria-pressed={platform === ''}
          data-testid="platform-all"
          onClick={() => setPlatform('')}
          className={cn('pressable rounded-full px-3 py-1 text-[0.875rem] font-semibold', platform === '' ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
        >
          {t('campaigns.allPlatforms')}
        </button>
        {(platforms.data?.platforms ?? []).map((p) => (
          <button
            key={p.key}
            type="button"
            aria-pressed={platform === p.key}
            data-testid={`platform-${p.key}`}
            data-state={p.connected ? 'connected' : p.built ? 'available' : 'coming'}
            onClick={() => setPlatform(platform === p.key ? '' : p.key)}
            className={cn(
              'pressable inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[0.875rem] font-medium',
              platform === p.key ? 'ring-2 ring-[var(--brand)]' : '',
              p.connected ? 'bg-[var(--color-surface)] shadow-[var(--shadow-card)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
            )}
            title={p.last_error ?? undefined}
          >
            <span className={cn('size-2 rounded-full', !p.connected && 'opacity-40')} style={{ background: platformColor(p.key) }} aria-hidden />
            {health(p) && (
              <span
                data-testid={`platform-health-${p.key}`}
                data-health={health(p) ?? undefined}
                title={t(`campaigns.health.${health(p)}`)}
                aria-label={t(`campaigns.health.${health(p)}`)}
                className={cn('size-2 rounded-full ring-2 ring-[var(--color-surface)]', health(p) === 'ok' ? 'bg-[var(--color-success)]' : health(p) === 'error' ? 'bg-[var(--color-danger)]' : health(p) === 'stale' ? 'bg-[var(--color-warning)]' : 'bg-[var(--color-ink-subtle)]')}
              />
            )}
            {t(`platforms.${p.key}`, { defaultValue: p.key })}
            <span className="text-[0.8125rem] text-[var(--color-ink-subtle)]">
              {p.connected ? t('campaigns.platformState.connected', { count: p.accounts }) : p.built ? t('campaigns.platformState.available') : t('campaigns.platformState.coming')}
              {p.connected && ` · ${t(`integrationState.${p.state}`)}`}
            </span>
          </button>
        ))}
      </div>

      <Tabs
        testId="campaigns-tabs"
        value={tab}
        onChange={setTab}
        className="mb-3"
        items={[{ key: 'overview', label: t('revenue.tab.overview') }, { key: 'operations' as const, label: t('campaignOps.tab') }, ...(sees(user, 'campaigns.section.revenue') ? [{ key: 'revenue' as const, label: t('revenue.tab.revenue') }] : [])]}
      />

      {tab === 'operations' ? (
        <OperationsPanel days={days} platform={platform} />
      ) : tab === 'revenue' && sees(user, 'campaigns.section.revenue') ? (
        <RevenuePanel days={days} platform={platform} />
      ) : isError ? (
        <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
      ) : isLoading || !data ? (
        <div className="space-y-3" aria-busy="true">
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-6">{Array.from({ length: 6 }).map((_, i) => <Skeleton key={i} className="h-28" />)}</div>
          <Skeleton className="h-64" />
        </div>
      ) : data.campaigns.length === 0 && (data.derived?.length ?? 0) > 0 ? (
        <DerivedCampaigns rows={data.derived ?? []} />
      ) : data.campaigns.length === 0 ? (
        <Card>
          <CardBody>
            <EmptyState
              icon={<Megaphone className="size-6" />}
              title={t('campaigns.emptyTitle')}
              body={t('campaigns.emptyBody')}
              actions={<Link to="/integrations"><Button variant="outline">{t('campaigns.connect')}</Button></Link>}
            />
          </CardBody>
        </Card>
      ) : (
        <div className="space-y-3">
          <SourceLevelBoard range={{ date_from: new Date(Date.now() - (days - 1) * 86_400_000).toISOString().slice(0, 10), date_to: new Date().toISOString().slice(0, 10) }} />
          <Overview data={data} money={money} />
        </div>
      )}

      <ClientRulesDrawer open={rulesOpen} onClose={() => setRulesOpen(false)} currency={currency} />
    </>
  )
}

/**
 * Campaigns named by the leads themselves, for a workspace with no synced ad account. The name is the lead's own data;
 * there is no spend, so there is no cost and no return, and the card says why in one line.
 */
function DerivedCampaigns({ rows }: { rows: NonNullable<CampaignsData['derived']> }) {
  const { t, i18n } = useTranslation()

  return (
    <Card>
      <CardBody>
        <p className="t-caption mb-3" data-testid="derived-note">{t('campaigns.derivedNote')}</p>
        <CompactList testId="derived-campaigns" label={t('campaigns.derivedNote')}>
          {rows.map((c) => {
            const rate = percentOf(c.qualified, c.leads)

            return (
              <CompactRow
                key={`${c.platform}:${c.name}`}
                testId="derived-campaign"
                tone={c.qualified > 0 ? 'good' : 'neutral'}
                mark={c.qualified > 0 ? t('campaigns.qualified') : t('campaigns.leads')}
                title={c.name}
                subtitle={`${t(`platforms.${c.platform}`, { defaultValue: c.platform })} · ${t('campaigns.qualified')} ${formatNumber(c.qualified, i18n.language)}${rate === null ? '' : ` · ${rate}%`}`}
                figure={formatNumber(c.leads, i18n.language)}
              />
            )
          })}
        </CompactList>
      </CardBody>
    </Card>
  )
}

function Overview({ data, money }: { data: CampaignsData; money: (v: number | null | undefined) => string }) {
  const { t, i18n } = useTranslation()
  const { totals } = data
  const insights = campaignInsights(data.campaigns, totals).slice(0, 6)
  const [decideChoice, setDecideTab] = useState<'attention' | 'proposals' | 'agents' | null>(null)
  // Alerts first when there are any, otherwise the changes waiting; the person's own pick wins.
  const decideTab = decideChoice ?? (insights.length > 0 ? 'attention' : 'proposals')
  const trend = spendTrend(data.campaigns, data.from, data.to)
  const hasSpend = totals.spend !== null
  const [source, setSource] = useState('')
  // On a phone the funnel, the ranking and the spend line are one panel the chips switch, not three stacked screens.
  const [deck, setDeck] = useState<'funnel' | 'rank' | 'trend'>('funnel')
  const deckOf = (key: 'funnel' | 'rank' | 'trend') => (deck !== key ? 'max-lg:hidden' : undefined)
  // Platform marks: who the volume came from. Pressing one narrows the ranked list below.
  const bySource = useMemo(() => {
    const m = new Map<string, number>()
    for (const c of data.campaigns) m.set(c.platform, (m.get(c.platform) ?? 0) + c.leads)
    return [...m].map(([key, count]) => ({ key, label: t(`platforms.${key}`, { defaultValue: key }), color: platformColor(key), count }))
  }, [data.campaigns, t])
  const shownCampaigns = source ? data.campaigns.filter((c) => c.platform === source) : data.campaigns

  return (
    <div className="space-y-3" data-testid="campaigns-overview">
      <Card>
        <CardBody className="space-y-3 max-sm:p-3 sm:space-y-4">
          {/* The marks: what it cost, what it brought, what it returned. A figure with no base is a dash. */}
          <div className="grid grid-cols-3 gap-1.5 sm:gap-2 lg:grid-cols-6">
            <Gate element="campaigns.field.spend"><Mark icon={CircleDollarSign} label={t('campaigns.spend')} value={money(totals.spend)} testId="ck-spend" /></Gate>
            <Mark icon={Users} label={t('campaigns.leads')} value={formatNumber(totals.leads, i18n.language)} testId="ck-leads" />
            <Mark icon={Target} label={t('campaigns.qualifiedRate')} value={totals.qualified_rate === null ? '—' : `${totals.qualified_rate}%`} testId="ck-qualified" />
            <Gate element="campaigns.field.cost_per">
              <Mark icon={BadgeDollarSign} label={t('campaigns.cpl')} value={money(totals.cpl)} testId="ck-cpl" />
              <Mark icon={Target} label={t('campaigns.cpql')} value={money(totals.cpql)} testId="ck-cpql" />
            </Gate>
            <Gate element="campaigns.field.roas">
              <Mark icon={TrendingUp} label={t('campaigns.roas')} value={totals.roas === null ? '—' : `${totals.roas}x`} testId="ck-roas" />
            </Gate>
          </div>

          <OptionChips label={t('home.analysis.title')} testId="campaign-deck" value={deck} onChange={(k) => setDeck(k as typeof deck)} className="lg:hidden"
            options={[{ key: 'funnel', label: t('home.analysis.funnel') }, { key: 'rank', label: t('home.analysis.rank') }, ...(hasSpend ? [{ key: 'trend', label: t('campaigns.spend') }] : [])]} />

          {/* Not "how many leads" but how many survived each step — the platform cannot show this. */}
          <div className={deckOf('funnel')}>
          <FunnelBoard
            testId="campaign-funnel"
            stages={(['leads', 'valid', 'engaged', 'qualified', 'appointments', 'won'] as const).map((key) => ({
              key,
              label: t(`campaigns.stage.${key}`),
              count: totals[key],
              // What one of this step cost: the number a buyer compares across platforms.
              cost: totals.spend !== null && totals[key] > 0 ? money(Math.round(totals.spend / totals[key])) : null,
            }))}
            sources={bySource}
            activeSource={source}
            onSourceChange={setSource}
          />
          </div>

          {/* Ranked by qualified leads, not by leads: volume flatters the cheapest traffic. */}
          <div className={deckOf('rank')}>
          <RankedRingBoard
            testId="campaign-ranking"
            limit={5}
            initialMetric="qualified"
            metrics={[
              { key: 'qualified', label: t('campaigns.stage.qualified'), format: (v) => formatNumber(v, i18n.language) },
              { key: 'leads', label: t('campaigns.leads'), format: (v) => formatNumber(v, i18n.language) },
              { key: 'won', label: t('campaigns.stage.won'), format: (v) => formatNumber(v, i18n.language) },
              { key: 'qualified_rate', label: t('campaigns.qualifiedRate'), format: (v) => `${v}%`, additive: false },
              ...(totals.spend !== null ? [{ key: 'spend', label: t('campaigns.spend'), format: (v: number) => money(v) }] : []),
            ]}
            rows={shownCampaigns.map((c) => ({
              key: c.id,
              label: c.name,
              color: platformColor(c.platform),
              href: `/campaigns/${c.id}`,
              values: { qualified: c.qualified, leads: c.leads, won: c.won, qualified_rate: c.qualified_rate, spend: c.spend },
            }))}
          />
          </div>

          {hasSpend && (
            <div className={deckOf('trend')}>
              <h2 className="t-card-title mb-1">{t('campaigns.spendTrend')}</h2>
              <AreaTrend
                testId="spend-trend"
                height={120}
                axes
                valueLabel={t('campaigns.spendTrend')}
                formatValue={(v) => money(v)}
                points={trend.map((p) => ({
                  label: new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short' }).format(new Date(p.date)),
                  value: p.value,
                }))}
              />
            </div>
          )}
        </CardBody>
      </Card>

      {/* Alerts, changes waiting for a decision and the agents: one board with three views instead of three stacked blocks. */}
      <section data-testid="campaign-decide">
        <Tabs
          testId="campaign-decide-tabs"
          className="mb-2"
          value={decideTab}
          onChange={setDecideTab}
          items={[
            ...(insights.length > 0 ? [{ key: 'attention' as const, label: `${t('campaigns.decide.attention')} · ${insights.length}` }] : []),
            { key: 'proposals' as const, label: t('campaigns.decide.proposals') },
            { key: 'agents' as const, label: t('campaigns.decide.agents') },
          ]}
        />
        {decideTab === 'attention' && insights.length > 0 ? (
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="campaign-insights">
            {insights.map((insight) => <InsightCard key={`${insight.key}-${insight.campaign.id}`} insight={insight} />)}
          </div>
        ) : decideTab === 'agents' ? (
          <AgentsPanel />
        ) : (
          <ProposalInbox currency={data.currency} />
        )}
      </section>

      <section>
        <h2 className="t-card-title mb-2 px-1">{t('campaigns.all')}</h2>
        <div className="grid gap-2 sm:grid-cols-2 sm:gap-3 xl:grid-cols-3" data-testid="campaign-grid">
          {data.campaigns.map((campaign) => <CampaignCard key={campaign.id} campaign={campaign} currency={data.currency} />)}
        </div>
      </section>
    </div>
  )
}

function Mark({ icon: Icon, label, value, testId }: { icon: LucideIcon; label: string; value: string; testId: string }) {
  return (
    <div className="flex min-w-0 items-center gap-2 rounded-xl bg-[var(--color-chrome-fill)] px-2 py-1.5 sm:px-3 sm:py-2" title={label}>
      <Icon className="size-4 shrink-0 max-sm:hidden text-[var(--color-ink-muted)]" aria-hidden />
      <span className="min-w-0">
        <span className="t-caption block truncate">{label}</span>
        <span className="block truncate text-[1rem] font-bold tabular-nums sm:text-[1.125rem]" dir="ltr" data-testid={testId}>{value}</span>
      </span>
    </div>
  )
}

export function InsightCard({ insight }: { insight: Insight }) {
  const { t } = useTranslation()
  const Icon = INSIGHT_ICON[insight.key]
  const c = insight.campaign

  return (
    <Link
      to={`/campaigns/${c.id}`}
      data-testid={`insight-${insight.key}`}
      className="flex items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)] hover:shadow-[var(--shadow-raised)]"
    >
      <span className="grid size-10 shrink-0 place-items-center rounded-full" style={{ background: TONE_TINT[insight.tone], color: TONE_COLOR[insight.tone] }} aria-hidden>
        <Icon className="size-5" />
      </span>
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[0.9375rem] font-semibold">{t(`campaigns.insight.${insight.key}`)}</span>
        <span className="block truncate text-[0.875rem] text-[var(--color-ink-muted)]" dir="auto">
          {/* A rate with no base is absent, never a made-up 0%. */}
          {c.name} · {c.qualified_rate === null || c.qualified_rate === undefined ? t('campaigns.insightLeads', { leads: c.leads }) : t('campaigns.insightFigures', { leads: c.leads, rate: c.qualified_rate })}
        </span>
      </span>
    </Link>
  )
}
