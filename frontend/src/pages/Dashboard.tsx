import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { SlidersHorizontal } from 'lucide-react'
import { Tabs } from '@/components/ui/Tabs'
import { cn } from '@/lib/cn'
import { useQuery } from '@tanstack/react-query'
import { LastUpdated } from '@/components/ui/LastUpdated'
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
import { AnalyticsBoard } from '@/components/dashboard/AnalyticsBoard'
import { HoldingOverview } from '@/components/company/HoldingOverview'
import { useApiError } from '@/hooks/useApiError'
import type { DashboardData } from '@/types/api'
import {
  Card, ErrorState, PageHeader, Skeleton, SkeletonCards,
} from '@/components/ui'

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
function FocusDeck({ canRecommend }: { canRecommend: boolean }) {
  const { t } = useTranslation()
  const [view, setView] = useState<'insights' | 'recommendations'>('insights')
  const active = canRecommend ? view : 'insights'
  return (
    <section className="space-y-2" data-testid="focus-deck">
      {canRecommend && (
        <Tabs<'insights' | 'recommendations'>
          testId="focus-tabs"
          value={view}
          onChange={setView}
          items={[
            { key: 'insights', label: t('dashboard.focus.insights') },
            { key: 'recommendations', label: t('dashboard.focus.recommendations') },
          ]}
        />
      )}
      {active === 'insights' ? (
        <Gate element="dashboard.widget.insights"><InsightCards /></Gate>
      ) : (
        <Gate element="dashboard.widget.recommendations"><RecommendationCards /></Gate>
      )}
    </section>
  )
}

type HomeTab = 'today' | 'performance' | 'health'

export function DashboardPage() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const translateError = useApiError()

  /*
   * One board, three faces. The home used to be eight blocks stacked into a 3,800 px column; it is now one
   * surface with pill tabs (today / performance / health) and a filter chip that opens the scope row only when asked.
   */
  const [params, setParams] = useSearchParams()
  const rawTab = params.get('tab')
  const tab: HomeTab = rawTab === 'performance' || rawTab === 'health' ? rawTab : 'today'
  const setTab = (next: HomeTab) => setParams(next === 'today' ? {} : { tab: next }, { replace: true })
  const [filtersOpen, setFiltersOpen] = useState(false)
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

  return (
    <>
      <LastUpdated at={dataUpdatedAt} />
      <PageHeader
        quietOnPhone
        title={user?.name ? t('dashboard.welcomeBack') : t('dashboard.title')}
        titleMuted={user?.name ? user.name.split(' ')[0] : undefined}
        filters={
          <div className="flex min-w-0 flex-wrap items-center gap-2" data-testid="dashboard-toolbar">
        <Tabs<HomeTab>
          testId="home-tabs"
          value={tab}
          onChange={setTab}
          items={[
            { key: 'today', label: t('dashboard.tabs.today') },
            { key: 'performance', label: t('dashboard.tabs.performance') },
            { key: 'health', label: t('dashboard.tabs.health') },
          ]}
        />
        {((data?.filters.projects.length ?? 0) > 0 || (data?.filters.users.length ?? 0) > 0) && (
          <button
            type="button"
            data-testid="dashboard-filters-toggle"
            aria-expanded={filtersOpen}
            onClick={() => setFiltersOpen((v) => !v)}
            className={cn(
              'pressable inline-flex items-center gap-1.5 rounded-[var(--radius-pill)] border px-3 py-1.5 text-[0.9375rem] font-medium',
              projectId || assignedTo || filtersOpen
                ? 'border-[var(--brand)] bg-[var(--brand-tint)] text-[var(--brand)]'
                : 'border-[var(--color-border)] text-[var(--color-ink-muted)]',
            )}
          >
            <SlidersHorizontal className="size-4" aria-hidden />
            {t('dashboard.filters')}
            {(projectId ? 1 : 0) + (assignedTo ? 1 : 0) > 0 && (
              <span className="tabular rounded-full bg-[var(--brand)] px-1.5 text-[0.75rem] text-white">{(projectId ? 1 : 0) + (assignedTo ? 1 : 0)}</span>
            )}
          </button>
        )}
            <DateRangeBar from={period.from} to={period.to} onChange={setPeriod} testId="range-filter" className="min-w-0 max-w-full" />
          </div>
        }
      />

      {(filtersOpen || projectId || assignedTo) && ((data?.filters.projects.length ?? 0) > 0 || (data?.filters.users.length ?? 0) > 0) && (
        <div className="mb-3 flex flex-col gap-1.5 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2.5" data-testid="dashboard-filters">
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
          {tab === 'today' && (
            <>
              {/* A brand-new workspace has nothing to show: what to do about that comes first, and leaves for good when done. */}
              <OnboardingChecklist />

              {/* Holding → company → project, when the workspace has companies at all. */}
              <Gate element="dashboard.widget.holding"><HoldingOverview /></Gate>

              {/* One board: figures, funnel, response gauge, work queue, sources, flow and people. */}
              <Gate element="dashboard.widget.board">
                <HomeBoard data={data} campaigns={canViewReports ? campaigns?.rows ?? null : null} days={journeyDays} scoped={Boolean(projectId || assignedTo)} listQuery={new URLSearchParams(Object.entries(filters).filter((e): e is [string, string] => Boolean(e[1]))).toString()} />
              </Gate>

              {/* What moved outside its normal range and the few things to look at first: one panel, two views. */}
              <FocusDeck canRecommend={canViewReports} />
            </>
          )}

          {tab === 'performance' && (
            <>
              {/* The whole promise in one row: arrived, automated, reached, followed up, waiting for the team, outcome. */}
              <Gate element="dashboard.widget.journey"><JourneyStrip days={journeyDays} /></Gate>

              {/* The second board: speed, campaigns, volume against quality and lead quality, as one component. */}
              <AnalyticsBoard data={data} campaigns={canViewReports ? campaigns?.rows ?? [] : null} loading={campaignsLoading} />
            </>
          )}

          {tab === 'health' && (
            /* Campaigns, tracking, automation, revenue, ranking and the month's best. */
            <Gate element="dashboard.widget.operations_home"><OperationsHome /></Gate>
          )}
        </div>
      )}
    </>
  )
}
