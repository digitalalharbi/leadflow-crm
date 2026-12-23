import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { Link } from 'react-router-dom'
import { ChevronDown } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { fetchCampaignQuality } from '@/features/conversations'
import { can, useAuth } from '@/stores/auth'
import { JourneyStrip } from '@/components/dashboard/JourneyStrip'
import { DateRangeBar } from '@/components/ui/DateRangeBar'
import { daysSince, defaultPeriod } from '@/lib/dateRange'
import { FilterChips } from '@/components/boards'
import { InsightCards } from '@/components/dashboard/InsightCards'
import { RecommendationCards } from '@/components/dashboard/RecommendationCards'
import { OperationsHome } from '@/components/dashboard/OperationsHome'
import { Gate } from '@/components/access/Gate'
import { OnboardingChecklist } from '@/components/OnboardingChecklist'
import { HomeBoard } from '@/components/dashboard/HomeBoard'
import { HoldingOverview } from '@/components/company/HoldingOverview'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import type { DashboardData } from '@/types/api'
import {
  Card, ErrorState, PageHeader, Skeleton, SkeletonCards,
} from '@/components/ui'
import {
  CampaignMatrix, CampaignQualityChart, ChartCard, DistributionBar,
  PlatformPerformanceChart, TEMPERATURE_COLOR,
  VelocityChart,
} from '@/components/charts'

/**
 * The first screen.
 *
 * Ordered by the question it answers rather than by what is easiest to draw:
 * the headline numbers, then where the pipeline leaks, then where the leads
 * come from and how good they are, then what has to happen today. Everything
 * on it is a link to the list it counts — a number nobody can act on is
 * decoration, and a dashboard full of decoration is why people stop opening
 * dashboards.
 */
export function DashboardPage() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const translateError = useApiError()

  const [projectId, setProjectId] = useState('')
  const [assignedTo, setAssignedTo] = useState('')
  const [period, setPeriod] = useState(() => defaultPeriod())
  const journeyDays = period.from ? daysSince(period.from) : 90

  const filters = {
    project_id: projectId || undefined,
    assigned_to: assignedTo || undefined,
    date_from: period.from || undefined,
    date_to: period.to || undefined,
  }

  const { data, isLoading, isError, error, refetch, dataUpdatedAt } = useQuery({
    queryKey: ['dashboard', filters],
    queryFn: () => apiGet<DashboardData>('/dashboard', filters),
    /*
     * Two minutes. This is the screen left open on a wall or a second monitor,
     * and the whole point of it is that nobody has to go and ask. Slower than
     * the work queue because a funnel does not change by the minute, and
     * because this is the most expensive query in the product — every manager
     * polling it at thirty seconds would be the first thing to fall over.
     */
    refetchInterval: 120_000,
  })

  /*
   * Campaign performance is reports-level data, and the endpoint enforces that.
   * Asking for it anyway on a rep's dashboard spent a 403 on every load and
   * then drew three cards and a link to a page they cannot open.
   */
  const canViewReports = can.viewReports(user)

  // The campaign and platform sections share one request — the same figures
  // answer both questions, and two endpoints would risk them disagreeing.
  const { data: campaigns, isLoading: campaignsLoading } = useQuery({
    queryKey: ['dashboard-campaigns', filters],
    queryFn: () => fetchCampaignQuality(filters),
    enabled: canViewReports,
  })

  // Open by default: on a wide screen the class that hides it never applies,
  // so this only decides what a phone shows before the first tap.
  const [analyticsOpen, setAnalyticsOpen] = useState(false)

  return (
    <>
      <LastUpdated at={dataUpdatedAt} />
      <PageHeader
        title={user?.name ? t('dashboard.welcomeBack') : t('dashboard.title')}
        titleMuted={user?.name ? user.name.split(' ')[0] : undefined}
        actions={
          <div className="flex flex-wrap gap-2">
            <DateRangeBar from={period.from} to={period.to} onChange={setPeriod} testId="range-filter" />

          </div>
        }
      />

      {((data?.filters.projects.length ?? 0) > 0 || (data?.filters.users.length ?? 0) > 0) && (
        <div className="mb-3 flex flex-col gap-1.5" data-testid="dashboard-filters">
          {(data?.filters.projects.length ?? 0) > 0 && (
            <FilterChips testId="project-filter" label={t('leads.project')} allLabel={t('dashboard.allProjects')} value={projectId} onChange={setProjectId}
              options={(data?.filters.projects ?? []).map((p) => ({ key: p.id, label: p.name }))} />
          )}
          {(data?.filters.users.length ?? 0) > 0 && (
            <FilterChips testId="owner-filter" label={t('leads.assignedTo')} allLabel={t('dashboard.allOwners')} value={assignedTo} onChange={setAssignedTo}
              options={(data?.filters.users ?? []).map((o) => ({ key: o.id, label: o.name }))} />
          )}
        </div>
      )}

      {isError ? (
        <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
      ) : isLoading || !data ? (
        <div className="space-y-3">
          <SkeletonCards count={5} />
          <div className="grid gap-3 lg:grid-cols-2">
            <Skeleton className="h-72" />
            <Skeleton className="h-72" />
          </div>
        </div>
      ) : (
        <div className="space-y-3">
          {/* A brand-new workspace has nothing to show: what to do about that comes first, and leaves for good when done. */}
          <OnboardingChecklist />

          {/* Holding → company → project, when the workspace has companies at all. */}
          <Gate element="dashboard.widget.holding"><HoldingOverview /></Gate>

          {/* One board: figures, funnel, response gauge, work queue, sources, flow and people. */}
          <Gate element="dashboard.widget.board">
            <HomeBoard data={data} campaigns={canViewReports ? campaigns?.rows ?? null : null} days={journeyDays} />
          </Gate>

          {/* The whole promise in one row: arrived, automated, reached, followed up, waiting for the team, outcome. */}
          <Gate element="dashboard.widget.journey"><JourneyStrip days={journeyDays} /></Gate>

          {/* What moved outside its normal range, and the few things to look at first. */}
          <Gate element="dashboard.widget.insights"><InsightCards /></Gate>
          {can.viewReports(user) && <Gate element="dashboard.widget.recommendations"><RecommendationCards /></Gate>}

          {/* Campaigns, tracking, automation, revenue, ranking and the month's best. */}
          <Gate element="dashboard.widget.operations_home"><OperationsHome /></Gate>

          {/*
            The six analytics cards stack to roughly sixteen screens on a phone
            and four on a laptop, which buries the two lists at the bottom that
            a rep actually opens the app for.

            They now fold at every size, not only below `sm`. A manager reading
            the funnel opens it deliberately; a rep opening the app at 9am wants
            the numbers and the two lists, and should not scroll past eight
            charts to reach them. One press, and it stays open for the session.
          */}
          <button
            type="button"
            onClick={() => setAnalyticsOpen((open) => !open)}
            aria-expanded={analyticsOpen}
            data-testid="toggle-analytics"
            className={cn(
              'pressable flex w-full items-center justify-between gap-2',
              'rounded-[var(--radius-card)] border border-[var(--color-line)]',
              'bg-[var(--color-surface)] px-3 py-2 text-[0.9375rem] font-medium',
            )}
          >
            {t('dashboard.analytics')}
            <ChevronDown
              className={cn('size-4 transition-transform', analyticsOpen && 'rotate-180')}
              aria-hidden
            />
          </button>

          <div className={cn('space-y-3', !analyticsOpen && 'hidden')}>
          <section className="grid gap-3 lg:grid-cols-2">
            {/*
              Beside the funnel, because it is the question the funnel provokes.
              The funnel says ten of forty reached an appointment; this says the
              ones that did waited three weeks for a first call — and that is
              the half somebody can act on this afternoon.
            */}
            <Gate element="dashboard.chart.velocity"><ChartCard
              title={t('charts.velocity.title')}
              description={t('charts.velocity.hint')}
              height={290}
              testId="velocity-card"
              empty={(data.velocity ?? []).every((step) => step.count === 0)}
              emptyMessage={t('dashboard.noLeadsYet')}
              table={{
                head: [
                  t('charts.velocity.step'),
                  t('charts.velocity.median'),
                  t('charts.velocity.sample'),
                ],
                rows: (data.velocity ?? []).map((step) => [
                  t(`charts.velocity.${step.step}`),
                  step.median_hours === null ? '—' : `${step.median_hours}h`,
                  step.count,
                ]),
              }}
            >
              <VelocityChart steps={data.velocity ?? []} />
            </ChartCard></Gate>

            {canViewReports && (
              <Gate element="dashboard.chart.campaign_quality"><ChartCard
                title={t('campaignQuality.title')}
                description={t('campaignQuality.subtitle')}
                height={290}
                loading={campaignsLoading}
                empty={(campaigns?.rows.length ?? 0) === 0}
                emptyMessage={t('campaignQuality.empty')}
                action={
                  <Link to="/reports" className="t-caption hover:text-[var(--brand)]">
                    {t('dashboard.viewReports')}
                  </Link>
                }
                testId="campaign-card"
              >
                <CampaignQualityChart rows={campaigns?.rows ?? []} />
              </ChartCard></Gate>
            )}
          </section>

          {canViewReports && (
            <Gate element="dashboard.chart.campaign_quality"><ChartCard
              title={t('campaignQuality.matrixTitle')}
              description={t('campaignQuality.matrixHint')}
              height={270}
              loading={campaignsLoading}
              empty={(campaigns?.rows.length ?? 0) < 2}
              emptyMessage={t('campaignQuality.needMoreCampaigns')}
              testId="matrix-card"
            >
              <CampaignMatrix rows={campaigns?.rows ?? []} />
            </ChartCard></Gate>
          )}

          <section className="grid gap-3 lg:grid-cols-2">
            {canViewReports && (
              <Gate element="dashboard.chart.platforms"><ChartCard
                title={t('dashboard.platformsTitle')}
                description={t('dashboard.platformsHint')}
                height={290}
                loading={campaignsLoading}
                empty={(campaigns?.rows.length ?? 0) === 0}
                emptyMessage={t('campaignQuality.empty')}
                testId="platforms-card"
              >
                <PlatformPerformanceChart rows={campaigns?.rows ?? []} />
              </ChartCard></Gate>
            )}

            <div className="grid gap-3">
              <Gate element="dashboard.chart.lead_quality"><ChartCard
                title={t('dashboard.qualityTitle')}
                description={t('dashboard.qualityHint')}
                height={120}
                empty={data.quality.every((segment) => segment.count === 0)}
                emptyMessage={t('dashboard.noOpenLeads')}
                testId="quality-card"
              >
                <DistributionBar
                  testId="quality-distribution"
                  segments={data.quality.map((segment) => ({
                    key: segment.key,
                    label: t(`temperature.${segment.key}`),
                    count: segment.count,
                    share: segment.share,
                    color: TEMPERATURE_COLOR[segment.key],
                    to: segment.key === 'hot' ? '/leads?view=hot' : `/leads?temperature[]=${segment.key}&open=1`,
                  }))}
                />
              </ChartCard></Gate>

            </div>
          </section>
          </div>

        </div>
      )}
    </>
  )
}
