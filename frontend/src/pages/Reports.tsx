import { Link, useSearchParams } from 'react-router-dom'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { DashboardFunnel, FilterChips, Hint, OptionChips, RankedRingBoard, TrendsBoard, type TrendRow } from '@/components/boards'
import { defaultPeriod, previousRange } from '@/lib/dateRange'
import { platformColor } from '@/components/charts'
import { DateRangeBar } from '@/components/ui/DateRangeBar'
import { Download, Link2, ShieldAlert, SlidersHorizontal } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { can, useAuth, useEntitled } from '@/stores/auth'
import { apiDownload, apiGet } from '@/lib/api'
import { fetchCampaignQuality } from '@/features/conversations'
import { fetchDrivers, type Drivers } from '@/features/drivers'
import { BreakdownTab } from '@/components/reports/BreakdownTab'
import { MarketingSalesTab } from '@/components/reports/MarketingSalesTab'
import { WeeklyReportsTab } from '@/components/reports/WeeklyReportsTab'
import { SalesIntelligence } from '@/components/reports/SalesIntelligence'
import { ShareTab } from '@/components/reports/ShareTab'
import { QualityTab } from '@/components/reports/QualityTab'
import { TeamBoard } from '@/components/reports/TeamBoard'
import { ContentSection, SiteSection } from '@/components/reports/ContentSiteBoards'
import { CompareToggle } from '@/components/reports/CompareToggle'
import { AnomalyStrip } from '@/components/reports/AnomalyStrip'
import { ConclusionsStrip } from '@/components/reports/ConclusionsStrip'
import { RecommendedActionList } from '@/components/insights/RecommendedActionList'
import { SalesFunnelSection } from '@/components/reports/SalesFunnelBoard'
import { ContactCoverageBoard } from '@/components/reports/ContactCoverageBoard'
import { ReportBoards } from '@/components/reports/ReportBoards'
import { CampaignsSection, PlatformsSection, SourcesSection } from '@/components/reports/ReportSections'
import { LossReasonsSection } from '@/components/reports/SalesIntelSections'
import { DecisionTab } from '@/components/reports/DecisionTab'
import { SalesIntelTab } from '@/components/reports/SalesIntelTab'
import { RealEstateTab } from '@/components/reports/RealEstateTab'
import { fetchProjects } from '@/features/leads'
import { SpendModal } from '@/components/reports/SpendModal'
import { InsightStrip } from '@/components/reports/InsightStrip'
import { useApiError } from '@/hooks/useApiError'
import { formatDate, formatNumber } from '@/lib/format'
import {
  Button, Card, ErrorState, Input, PageHeader, Skeleton,
} from '@/components/ui'
import { SERIES } from '@/components/charts/palette'
import {
  DistributionBar,
  TEMPERATURE_COLOR,
} from '@/components/charts'
import type { DashboardData, Project, Ref } from '@/types/api'
import { cn } from '@/lib/cn'

/** The views, grouped by the question they answer. A group with one view is its own pill. */
export const TAB_GROUPS = [
  { id: 'summary', tabs: ['overview', 'weekly'] },
  { id: 'performance', tabs: ['decision', 'drivers', 'marketing', 'breakdown'] },
  { id: 'sources', tabs: ['platforms', 'campaigns', 'content', 'site'] },
  { id: 'sales', tabs: ['quality', 'intel', 'salesfunnel', 'lost'] },
  { id: 'team', tabs: ['team'] },
  { id: 'real_estate', tabs: ['real_estate'] },
  { id: 'share', tabs: ['share'] },
] as const

const TABS = ['overview', 'decision', 'real_estate', 'intel', 'marketing', 'quality', 'campaigns', 'platforms', 'content', 'site', 'breakdown', 'salesfunnel', 'team', 'lost', 'drivers', 'weekly', 'share'] as const
type Tab = (typeof TABS)[number]

/** The analyses that come with the advanced-reports feature; the server refuses their data on a plan without it. */
const ADVANCED: readonly Tab[] = ['quality', 'campaigns', 'platforms', 'content', 'site', 'drivers', 'share']

/**
 * Reports, as five questions rather than seven groupings of the same table.
 *
 * The old page offered a type switcher over one shared row shape, which meant
 * every question got the same answer in a different order. Each tab now uses
 * the visualisation its question deserves, and they all read from one filter
 * set at the top so moving between them keeps the period you were looking at.
 */
export function ReportsPage() {
  const { t } = useTranslation()
  const translateError = useApiError()

  const [params] = useSearchParams()
  const user = useAuth((s) => s.user)
  // `?tab=share&new=1` is where the command palette's "create a report" lands: the builder is already open.
  const advanced = useEntitled('advanced_reports')
  const exportsOn = useEntitled('exports')
  // The real-estate tab exists only where a project runs on the real-estate template: no empty tab for anybody else.
  const templates = useQuery({ queryKey: ['projects-lite'], queryFn: fetchProjects, staleTime: 60_000 })
  const hasRealEstate = (templates.data ?? []).some((p) => p.sales_template === 'real_estate')
  const canShare = can.has(user, 'reports_share.view')
  const visibleTabs = TABS.filter((key) => (advanced || !ADVANCED.includes(key)) && (key !== 'real_estate' || hasRealEstate) && (key !== 'share' || canShare))
  const groups = TAB_GROUPS
    .map((g) => ({ id: g.id, tabs: (g.tabs as readonly Tab[]).filter((key) => visibleTabs.includes(key)) }))
    .filter((g) => g.tabs.length > 0)
  const [tab, setTab] = useState<Tab>(() => (visibleTabs as readonly string[]).includes(params.get('tab') ?? '') ? (params.get('tab') as Tab) : 'overview')
  const group = groups.find((g) => g.tabs.includes(tab))
  // The same period the dashboard opens on, so the two screens count the same leads until somebody chooses otherwise.
  const [dateFrom, setDateFrom] = useState(() => defaultPeriod().from)
  const [dateTo, setDateTo] = useState(() => defaultPeriod().to)
  const [projectId, setProjectId] = useState('')
  const [platform, setPlatform] = useState('')
  const [assignedTo, setAssignedTo] = useState('')
  const [compare, setCompare] = useState(true)
  // A phone shows the period presets and the compare switch; the custom dates and the chip filters open from one button.
  const [moreFilters, setMoreFilters] = useState(false)
  const [spendOpen, setSpendOpen] = useState(false)

  const filters = {
    date_from: dateFrom || undefined,
    date_to: dateTo || undefined,
    project_id: projectId || undefined,
    'platform[]': platform || undefined,
    assigned_to: assignedTo || undefined,
  }

  // The overview is read from the dashboard route: a role with reports and no dashboard has no overview, and is not refused asking.
  const canDashboard = can.has(user, 'dashboard.view')

  // The dashboard payload already answers the overview questions; a second
  // endpoint would be a second set of numbers to keep in agreement.
  const overview = useQuery({
    queryKey: ['reports-overview', filters],
    queryFn: () => apiGet<DashboardData>('/dashboard', filters),
    enabled: tab === 'overview' && canDashboard,
  })

  // The period before, same length, so every headline figure carries its change. All time has no before.
  const before = previousRange(dateFrom, dateTo)
  const boardFilters = { ...filters, compare: compare && before !== null }
  const overviewBefore = useQuery({
    queryKey: ['reports-overview-before', filters, before],
    queryFn: () => apiGet<DashboardData>('/dashboard', { ...filters, date_from: before?.from, date_to: before?.to }),
    enabled: tab === 'overview' && canDashboard && before !== null && compare,
  })

  const campaigns = useQuery({
    queryKey: ['reports-campaigns', filters],
    queryFn: () => fetchCampaignQuality(filters),
    enabled: tab === 'campaigns' || tab === 'platforms',
  })

  /*
   * The feedback half of the reports: a behaviour on one axis, the outcome on
   * the other. It honours the same filters as the rest, so "does speed matter"
   * can be asked of one project rather than only of the whole workspace.
   */
  const drivers = useQuery({
    queryKey: ['reports-drivers', filters],
    queryFn: () => fetchDrivers(filters),
    enabled: tab === 'drivers',
  })

  // The filter options ride along with whichever query is already running.
  const projects: Project[] = (overview.data?.filters.projects ?? []) as unknown as Project[]
  const owners: Ref[] = overview.data?.filters.users ?? []

  const fresh = defaultPeriod()
  const hasFilters = Boolean(dateFrom !== fresh.from || dateTo !== fresh.to || projectId || platform || assignedTo)

  const clear = () => {
    setDateFrom('')
    setDateTo('')
    setProjectId('')
    setPlatform('')
    setAssignedTo('')
  }

  return (
    <>
      <LastUpdated at={overview.dataUpdatedAt || undefined} />
      <PageHeader
        title={t('reports.title')}
        subtitle={t('reports.subtitle')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {/* Data quality moved here from the main menu: it is a report about the data. */}
            {canShare && tab !== 'share' && (
              <Button icon={<Link2 className="size-4" />} onClick={() => setTab('share')} data-testid="open-share-links">{t('reports.shareLink')}</Button>
            )}
            {can.has(user, 'leads.export') && (
              <Link to="/data-quality" data-testid="open-data-quality">
                <Button variant="ghost" icon={<ShieldAlert className="size-4" />}>{t('nav.dataQuality')}</Button>
              </Link>
            )}
          {tab === 'campaigns' && exportsOn ? (
            <Button
              variant="outline"
              icon={<Download className="size-4" />}
              onClick={() => void apiDownload('/reports/campaign-quality/export', filters, 'campaign-quality.csv')}
            >
              {t('reports.exportCsv')}
            </Button>
          ) : null}
          </div>
        }
      />

      {/* What to read first, before any table. */}
      <InsightStrip />

      <Card className="mb-4 overflow-hidden">
        {/* Seven places, not thirteen tabs: a group is one question, its chips are the views of it. One filter set under both. */}
        <div className="flex flex-wrap items-center gap-1 border-b border-[var(--color-line)] p-2" data-testid="report-tabs">
          {groups.map((g) => {
            const active = g.id === group?.id
            const single = g.tabs.length === 1

            return (
              <button
                key={g.id}
                type="button"
                onClick={() => setTab(active ? tab : g.tabs[0])}
                data-testid={single ? `tab-${g.tabs[0]}` : `group-${g.id}`}
                aria-current={active}
                className={cn(
                  'rounded-full px-3 py-1.5 text-[0.9375rem] font-medium whitespace-nowrap transition-colors',
                  active ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : 'text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-sunken)] hover:text-[var(--color-ink)]',
                )}
              >
                {t(single ? `reports.tabs.${g.tabs[0]}` : `reports.groups.${g.id}`)}
              </button>
            )
          })}
        </div>
        {group && group.tabs.length > 1 && (
          <div className="flex flex-wrap items-center gap-1 border-b border-[var(--color-line)] px-2 py-1.5" data-testid="report-subtabs">
            {group.tabs.map((key) => (
              <button
                key={key}
                type="button"
                onClick={() => setTab(key)}
                data-testid={`tab-${key}`}
                aria-current={tab === key}
                className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.875rem] font-semibold whitespace-nowrap', tab === key ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
              >
                {t(`reports.tabs.${key}`)}
              </button>
            ))}
          </div>
        )}

        <div className={cn('space-y-2 bg-[var(--color-surface-muted)] p-3', tab === 'share' && 'hidden')} data-testid="report-filters">
          <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
            <DateRangeBar from={dateFrom} to={dateTo} onChange={(r) => { setDateFrom(r.from); setDateTo(r.to) }} testId="report-range" />
            {/* The two dates share the row on a phone (each shrinks), so neither is pushed out of the card; fixed width from `sm` up. */}
            <div className={cn('flex w-full min-w-0 items-center gap-1.5 sm:w-auto', !moreFilters && 'max-sm:hidden')}>
              <span className="t-caption">{t('common.from')}</span>
              <Input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} aria-label={t('common.from')} data-testid="report-date-from" containerClassName="min-w-0 flex-1 sm:w-36 sm:flex-none" />
              <span className="t-caption">{t('common.to')}</span>
              <Input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} aria-label={t('common.to')} data-testid="report-date-to" containerClassName="min-w-0 flex-1 sm:w-36 sm:flex-none" />
            </div>
            <CompareToggle value={compare} onChange={setCompare} disabled={before === null} />
            <button type="button" onClick={() => setMoreFilters((v) => !v)} aria-expanded={moreFilters} data-testid="report-filters-toggle"
              className={cn('pressable inline-flex items-center gap-1.5 rounded-[var(--radius-pill)] border px-3 py-1.5 text-[0.9375rem] font-medium', moreFilters || projectId || platform || assignedTo ? 'border-[var(--brand)] bg-[var(--brand-tint)] text-[var(--brand)]' : 'border-[var(--color-border)] text-[var(--color-ink-muted)]')}>
              <SlidersHorizontal className="size-4" aria-hidden />{t('dashboard.filters')}
            </button>
            {hasFilters && <Button variant="ghost" onClick={clear} data-testid="report-clear">{t('common.clearFilters')}</Button>}
          </div>
          <div className={cn('space-y-2', !moreFilters && 'hidden')}>
          <FilterChips testId="report-platform" label={t('boards.platforms')} allLabel={t('boards.filters.all')} value={platform} onChange={setPlatform}
            options={['meta', 'snapchat', 'tiktok', 'google_ads', 'linkedin', 'website'].map((key) => ({ key, label: t(`platforms.${key}`, { defaultValue: key }), color: platformColor(key) }))} />
          {projects.length > 0 && <FilterChips testId="report-project" label={t('boards.projects')} allLabel={t('boards.filters.all')} value={projectId} onChange={setProjectId} options={projects.map((p) => ({ key: p.id, label: p.name }))} />}
          {owners.length > 0 && <FilterChips testId="report-owner" label={t('boards.owners')} allLabel={t('boards.filters.all')} value={assignedTo} onChange={setAssignedTo} options={owners.map((o) => ({ key: o.id, label: o.name }))} />}
          </div>
        </div>
      </Card>

      {tab !== 'share' && <AnomalyStrip enabled={can.has(user, 'analytics.view')} />}
      {tab !== 'share' && <ConclusionsStrip filters={boardFilters} enabled={can.has(user, 'analytics.view') && !can.external(user)} />}
      {tab !== 'share' && can.has(user, 'analytics.view') && <RecommendedActionList />}

      {tab === 'overview' && (
        <OverviewTab query={overview} before={compare ? overviewBefore.data : undefined} translateError={translateError} range={{ from: dateFrom, to: dateTo }} previous={before} />
      )}

      {tab === 'campaigns' && (
        <div className="space-y-3">
          {/* The cost is a dash until somebody enters what the ads cost, so the way to enter it sits with the board that shows the dashes. */}
          <div className="flex justify-end">
            <Button variant="outline" size="sm" onClick={() => setSpendOpen(true)} data-testid="open-spend">{t('campaignQuality.addSpend')}</Button>
          </div>
          <SpendModal open={spendOpen} onClose={() => setSpendOpen(false)} campaigns={campaigns.data?.rows ?? []} />
          <ReportBoards sections={['campaigns']} filters={boardFilters} hasData={(d) => (d.campaigns?.length ?? 0) > 0} testId="report-campaign-quality">
            {(ctx) => <CampaignsSection ctx={ctx} />}
          </ReportBoards>
        </div>
      )}

      {tab === 'platforms' && (
        <ReportBoards sections={['platforms', 'sources']} filters={boardFilters} hasData={(d) => (d.platforms?.length ?? 0) > 0 || (d.sources?.length ?? 0) > 0} testId="report-platforms">
          {(ctx) => (
            <>
              <PlatformsSection ctx={ctx} />
              <SourcesSection ctx={ctx} />
            </>
          )}
        </ReportBoards>
      )}

      {tab === 'team' && (
        <div className="space-y-4">
          {/* Who is doing what with the leads they were given — fairly, with the volume each carried. */}
          <ContactCoverageBoard filters={filters} translateError={translateError} />
          <SalesIntelligence dateFrom={dateFrom} projectId={projectId} />
          <TeamBoard filters={filters} translateError={translateError} />
        </div>
      )}

      {tab === 'lost' && (
        <ReportBoards sections={['loss_reasons']} filters={boardFilters} hasData={(d) => (d.loss_reasons?.rows.length ?? 0) > 0} testId="report-lost">
          {(ctx) => <LossReasonsSection ctx={ctx} />}
        </ReportBoards>
      )}

      {tab === 'salesfunnel' && (
        <ReportBoards sections={['sales_funnel']} filters={boardFilters} hasData={(d) => (d.sales_funnel?.stages.length ?? 0) > 0} testId="report-sales-funnel">
          {(ctx) => <SalesFunnelSection ctx={ctx} />}
        </ReportBoards>
      )}

      {tab === 'content' && (
        <ReportBoards sections={['content']} filters={boardFilters} hasData={(d) => (d.content?.length ?? 0) > 0} testId="report-content">
          {(ctx) => <ContentSection ctx={ctx} />}
        </ReportBoards>
      )}

      {tab === 'site' && (
        <ReportBoards sections={['site']} filters={boardFilters} hasData={(d) => (d.site?.length ?? 0) > 0} testId="report-site">
          {(ctx) => <SiteSection ctx={ctx} />}
        </ReportBoards>
      )}

      {tab === 'breakdown' && <BreakdownTab filters={boardFilters} />}

      {tab === 'drivers' && <DriversTab query={drivers} translateError={translateError} />}

      {tab === 'real_estate' && <RealEstateTab dateFrom={dateFrom || undefined} dateTo={dateTo || undefined} projectId={projectId || undefined} source={platform || undefined} ownerId={assignedTo || undefined} />}
      {tab === 'decision' && <DecisionTab filters={{ from: dateFrom || undefined, to: dateTo || undefined, project_id: projectId || undefined, platform: platform || undefined }} />}

      {tab === 'intel' && <SalesIntelTab dateFrom={dateFrom || undefined} dateTo={dateTo || undefined} projectId={projectId || undefined} source={platform || undefined} ownerId={assignedTo || undefined} />}

      {tab === 'marketing' && <MarketingSalesTab filters={boardFilters} />}

      {tab === 'quality' && <QualityTab filters={boardFilters} />}

      {tab === 'weekly' && <WeeklyReportsTab />}
      {tab === 'share' && <ShareTab startOpen={params.get('new') === '1'} />}
    </>
  )
}

/**
 * Does any of it actually predict a sale? Speed and score are two claims, so two chips pick which one the single ring + ranked
 * board shows; leads and won add up on the ring, the win rate never does (it ranks, it does not slice). Both state the cohort cut.
 */
function DriversTab({
  query,
  translateError,
}: {
  query: ReturnType<typeof useQuery<Drivers>>
  translateError: (error: unknown) => string
}) {
  const { t, i18n } = useTranslation()
  const [dim, setDim] = useState<'speed' | 'score'>('speed')
  const data = query.data

  if (query.isError) {
    return <Card><ErrorState message={translateError(query.error)} onRetry={() => void query.refetch()} /></Card>
  }
  if (query.isLoading || !data) return <Skeleton className="h-64" />

  const list = dim === 'speed'
    ? data.speed.buckets.map((b) => ({ ...b, key: b.bucket }))
    : data.score.bands.map((b) => ({ ...b, key: b.band }))
  const empty = list.every((row) => row.leads === 0)
  const cut = formatDate(data.speed.matured_before, i18n.language)
  const num = (v: number) => formatNumber(v, i18n.language)

  return (
    <Card className="min-w-0 space-y-3 p-4" data-testid="drivers-board">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <OptionChips
          label={t('boards.metric')}
          testId="drivers-dim"
          value={dim}
          onChange={(k) => setDim(k as 'speed' | 'score')}
          options={[{ key: 'speed', label: t('charts.drivers.speedTitle') }, { key: 'score', label: t('charts.drivers.scoreTitle') }]}
        />
        <Hint text={`${t(dim === 'speed' ? 'charts.drivers.speedHint' : 'charts.drivers.scoreHint')} · ${t('charts.drivers.matured', { date: cut })}${data.speed.excluded > 0 && dim === 'speed' ? ` · ${t('charts.drivers.excluded', { count: data.speed.excluded })}` : ''}`} />
      </div>
      {empty ? (
        <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="drivers-empty" title={t('charts.drivers.emptyYoung', { date: cut })}>—</p>
      ) : (
        <RankedRingBoard
          testId="drivers-ranked"
          rows={list.map((row, i) => ({ key: row.key, label: t(`charts.drivers.${row.key}`), color: SERIES[i % SERIES.length], values: { leads: row.leads, won: row.won, win_rate: row.win_rate } }))}
          metrics={[
            { key: 'leads', label: t('campaignQuality.leads'), format: num },
            { key: 'won', label: t('campaignQuality.won'), format: num },
            { key: 'win_rate', label: t('campaignQuality.winRate'), format: (v) => `${v}%`, additive: false },
          ]}
          initialMetric="win_rate"
        />
      )}
    </Card>
  )
}

/**
 * The overview as one board: the conversion funnel (overall rate, biggest leak, platform marks) over the period-against-previous
 * trends, and the lead quality as a strip under them. The same components the dashboard, a live link and a saved report draw.
 * A figure with no earlier period is a dash, never a fall; each rate is worked from the stage before it.
 */
function OverviewTab({
  query,
  before,
  translateError,
  range,
  previous,
}: {
  query: ReturnType<typeof useQuery<DashboardData>>
  before?: DashboardData
  translateError: (error: unknown) => string
  range: { from: string; to: string }
  previous: { from: string; to: string } | null
}) {
  const { t, i18n } = useTranslation()
  const [deck, setDeck] = useState<'funnel' | 'compare'>('funnel')
  const data = query.data

  if (query.isError) {
    return <Card><ErrorState message={translateError(query.error)} onRetry={() => void query.refetch()} /></Card>
  }

  if (query.isLoading || !data) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-80" />
      </div>
    )
  }

  /** How many leads reached a stage, which is what the funnel and rates mean. */
  const stage = (d: DashboardData | undefined, key: string) => d?.funnel.find((row) => row.key === key)?.count
  const num = (v: number) => formatNumber(v, i18n.language)
  const pct = (v: number) => `${v < 10 ? v.toFixed(1) : Math.round(v)}%`
  const rows: TrendRow[] = [
    { key: 'total', label: t('dashboard.totalLeads'), current: data.summary.total_leads, previous: before?.summary.total_leads, format: num },
    { key: 'contacted', label: t('campaignQuality.contacted'), current: stage(data, 'contacted'), previous: stage(before, 'contacted'), format: num },
    { key: 'qualified', label: t('dashboard.qualified'), current: stage(data, 'qualified'), previous: stage(before, 'qualified'), format: num },
    { key: 'hot', label: t('dashboard.hotLeads'), current: data.summary.hot_leads, previous: before?.summary.hot_leads, format: num },
    { key: 'appointment', label: t('dashboard.appointments'), current: stage(data, 'appointment'), previous: stage(before, 'appointment'), format: num },
    { key: 'won', label: t('dashboard.won'), current: stage(data, 'won'), previous: stage(before, 'won'), format: num },
    { key: 'conversion', label: t('boards.overall'), current: data.summary.conversion_rate, previous: before?.summary.conversion_rate, format: pct },
    { key: 'lost', label: t('dashboard.lost'), current: data.summary.lost, previous: before?.summary.lost, format: num, invert: true },
  ]

  return (
    <Card className="min-w-0 space-y-4 p-4" data-testid="report-overview">
      {/* On a phone the funnel and the period comparison are one panel the chips switch, not two stacked screens. */}
      <OptionChips label={t('home.analysis.title')} testId="overview-deck" value={deck} onChange={(k) => setDeck(k as 'funnel' | 'compare')} className="lg:hidden"
        options={[{ key: 'funnel', label: t('home.analysis.funnel') }, { key: 'compare', label: t('home.analysis.compare') }]} />
      <div className={cn(deck !== 'funnel' && 'max-lg:hidden')}>
        <DashboardFunnel funnel={data.funnel} byPlatform={data.charts.by_platform} />
      </div>
      <div className={cn('border-t border-[var(--color-line)] pt-3 max-lg:border-t-0 max-lg:pt-0', deck !== 'compare' && 'max-lg:hidden')}>
        <TrendsBoard
          rows={rows}
          currentLabel={`${range.from} → ${range.to}`}
          previousLabel={previous ? `${previous.from} → ${previous.to}` : '—'}
          testId="report-trends"
        />
      </div>
      <DistributionBar
        testId="report-quality"
        segments={data.quality.map((segment) => ({
          key: segment.key,
          label: t(`temperature.${segment.key}`),
          count: segment.count,
          share: segment.share,
          color: TEMPERATURE_COLOR[segment.key],
          to: `/leads?temperature[]=${segment.key}`,
        }))}
      />
    </Card>
  )
}
