import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Bot, CalendarCheck, FileText, Flame, Plug, Target, Trophy, Users, Zap, type LucideIcon } from 'lucide-react'
import { DashboardFunnel } from '@/components/boards/DashboardFunnel'
import { RankedRingBoard, type RankedRow } from '@/components/boards/RankedRingBoard'
import { brandRamp } from '@/components/visual'
import type { Tone } from '@/components/visual/tones'
import { useTranslation } from 'react-i18next'
import { useAuth, can } from '@/stores/auth'
import { formatNumber, formatRelative } from '@/lib/format'
import {
  Badge, BoardCard, BoardGrid, Card, CardBody, CardHeader, EmptyState, MetricPill, Skeleton, StatusBadge,
  TemperatureBadge,
} from '@/components/ui'
import { fetchLeads } from '@/features/leads'
import { fetchRules, flatConditions } from '@/features/automation'
import { useCampaigns } from '@/features/campaigns'
import { CampaignCard } from '@/components/campaigns/CampaignCard'
import { AutomationPackCard } from '@/components/projects/AutomationPackCard'
import {
  fetchProjectActivity, fetchProjectReport, fetchProjectSummary, type ReportRow,
} from '@/features/projectWorkspace'

/**
 * One project, seen from inside it.
 *
 * Each tab is an existing question asked of one project rather than of the
 * whole workspace, which is what people mean when they open a project: not
 * "what is the system doing" but "how is this one going". The data is the same
 * data; nothing here is a second source of truth.
 */

/* ---------------------------------------------------------------- overview */

export function ProjectNumbers({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation()

  const { data, isLoading } = useQuery({
    queryKey: ['project-summary', projectId],
    queryFn: () => fetchProjectSummary(projectId),
  })

  if (isLoading) return <Skeleton className="h-40" />

  const s = data?.summary
  // The qualified pill reads the funnel's own count so the pill and the bar below it never disagree.
  const qualified = data?.funnel.find((step) => step.key === 'qualified')?.count ?? s?.qualified
  const base = `/leads?project_id=${projectId}`
  const pill = (key: string, label: string, value: number | undefined, to: string, tone: Tone, icon: LucideIcon) => (
    <Link key={key} to={to} className="min-w-0" data-testid={`project-number-${key}`}>
      <MetricPill label={label} value={value === undefined ? null : formatNumber(value, i18n.language)} tone={tone} icon={icon} className="w-full justify-between px-3 py-1.5 text-[0.9375rem]" />
    </Link>
  )

  // One board: the five counts are links into the lists they count, and the funnel below is the same project's route to a sale.
  return (
    <Card data-testid="project-numbers">
      <CardBody className="space-y-3">
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
          {pill('total', t('projects.workspace.total'), s?.total_leads, base, 'brand', Users)}
          {pill('qualified', t('projects.workspace.qualified'), qualified, `${base}&qualification_status=qualified`, 'good', Target)}
          {pill('hot', t('projects.workspace.hot'), s?.hot_leads, `${base}&temperature[]=hot`, 'warn', Flame)}
          {pill('appointments', t('projects.workspace.appointments'), s?.appointments, `${base}&status[]=appointment`, 'neutral', CalendarCheck)}
          {pill('won', t('projects.workspace.won'), s?.won, `${base}&status[]=won`, 'good', Trophy)}
        </div>
        {data && data.funnel.length > 0 && (
          <DashboardFunnel funnel={data.funnel} byPlatform={data.charts.by_platform} projectId={projectId} />
        )}
      </CardBody>
    </Card>
  )
}

/**
 * The project's three headline counts as one slim strip, shown above every tab except the overview (which has the full
 * board), so whichever tab someone is in they still see how the project stands. Same query as the overview, so it costs
 * nothing extra; each pill opens the list it counts.
 */
export function ProjectContextStrip({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['project-summary', projectId], queryFn: () => fetchProjectSummary(projectId) })
  const s = data?.summary
  const base = `/leads?project_id=${projectId}`
  const item = (key: string, label: string, value: number | undefined, to: string, tone: Tone, icon: LucideIcon) => (
    <Link key={key} to={to} className="min-w-0" data-testid={`project-context-${key}`}>
      <MetricPill label={label} value={value === undefined || value === null ? null : formatNumber(value, i18n.language)} tone={tone} icon={icon} />
    </Link>
  )

  return (
    <div className="mb-3 flex flex-wrap items-center gap-1.5" data-testid="project-context">
      {item('total', t('projects.workspace.total'), s?.total_leads, base, 'brand', Users)}
      {item('hot', t('projects.workspace.hot'), s?.hot_leads, `${base}&temperature[]=hot`, 'warn', Flame)}
      {item('appointments', t('projects.workspace.appointments'), s?.appointments, `${base}&status[]=appointment`, 'neutral', CalendarCheck)}
      {item('won', t('projects.workspace.won'), s?.won, `${base}&status[]=won`, 'good', Trophy)}
    </div>
  )
}

/* ------------------------------------------------------------------- leads */

export function ProjectLeads({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation()

  const { data, isLoading } = useQuery({
    queryKey: ['project-leads', projectId],
    queryFn: () => fetchLeads({ project_id: projectId, per_page: 15 }),
  })

  if (isLoading) return <Skeleton className="h-40" />

  const leads = data?.data ?? []

  return (
    <Card>
      <CardHeader
        title={t('projects.workspace.leadsTitle')}
        description={t('projects.workspace.leadsCount', { count: data?.meta?.total ?? leads.length })}
        action={
          <Link
            to={`/leads?project_id=${projectId}`}
            className="t-small text-[var(--brand)] hover:underline"
          >
            {t('projects.workspace.seeAll')}
          </Link>
        }
      />
      {leads.length === 0 ? (
        <CardBody>
          <div data-testid="project-leads-empty"><EmptyState className="py-8" icon={<Users className="size-6" />} title={t('projects.workspace.noLeads')} next={{ label: t('projects.tabs.integrations'), to: '/integrations' }} /></div>
        </CardBody>
      ) : (
        <CardBody>
          <BoardGrid as="ul" min="17rem" testId="project-leads" className="list-none p-0">
            {leads.map((lead) => (
              <BoardCard
                key={lead.id}
                as="li"
                testId={`project-lead-${lead.id}`}
                title={lead.full_name}
                icon={Users}
                tone={lead.temperature === 'hot' ? 'warn' : 'neutral'}
                what={<div className="flex flex-wrap items-center gap-1.5"><StatusBadge status={lead.status} /><TemperatureBadge temperature={lead.temperature} /></div>}
                decision={lead.next_follow_up_at ? formatRelative(lead.next_follow_up_at, i18n.language) : '—'}
                foot={<Link to={`/leads/${lead.id}`} className="t-small font-semibold text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center">{t('projects.open')}</Link>}
              />
            ))}
          </BoardGrid>
        </CardBody>
      )}
    </Card>
  )
}

/* --------------------------------------------------------------- campaigns */

export function ProjectCampaigns({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation()

  const { data, isLoading } = useQuery({
    queryKey: ['project-campaigns', projectId],
    queryFn: () => fetchProjectReport(projectId, 'campaign'),
  })

  const platforms = useQuery({
    queryKey: ['project-platforms', projectId],
    queryFn: () => fetchProjectReport(projectId, 'platform'),
  })

  // The campaigns as the campaigns screen draws them — cost, quality, a way in
  // to their ads — for the people allowed to see money.
  const user = useAuth((s) => s.user)
  const money = can.viewReports(user)
  const campaigns = useCampaigns(30, '', projectId, money)

  if (isLoading) return <Skeleton className="h-40" />

  return (
    <div className="space-y-3">
      {money && (campaigns.data?.campaigns.length ?? 0) > 0 && (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-testid="project-campaign-cards">
          {campaigns.data!.campaigns.map((campaign) => (
            <CampaignCard key={campaign.id} campaign={campaign} currency={campaigns.data!.currency} />
          ))}
        </div>
      )}
      <RowsCard
        title={t('projects.workspace.campaignsTitle')}
        rows={data?.rows ?? []}
        empty={t('projects.workspace.noCampaigns')}
        lang={i18n.language}
        testId="project-campaigns"
      />
      <RowsCard
        title={t('projects.workspace.platformsTitle')}
        rows={platforms.data?.rows ?? []}
        empty={t('projects.workspace.noPlatforms')}
        lang={i18n.language}
        testId="project-platforms"
        translateLabel={(label) => t(`platforms.${label}`, { defaultValue: label })}
      />
    </div>
  )
}

function RowsCard({
  title, rows, empty, lang, testId, translateLabel,
}: {
  title: string
  rows: ReportRow[]
  empty: string
  lang: string
  testId: string
  translateLabel?: (label: string) => string
}) {
  const { t } = useTranslation()

  const ramp = brandRamp(Math.max(3, rows.length))

  return (
    <Card data-testid={testId}>
      <CardHeader title={title} />
      {rows.length === 0 ? (
        <CardBody><p className="t-caption">{empty}</p></CardBody>
      ) : (
        <CardBody>
          <RankedRingBoard
            testId={`${testId}-ranking`}
            initialMetric="total"
            rows={rows.map((row, index): RankedRow => ({
              key: row.key,
              label: translateLabel ? translateLabel(row.label) : row.label,
              color: ramp[index % ramp.length],
              values: { total: row.total, qualified: row.qualified, won: row.won, rate: row.conversion_rate },
            }))}
            metrics={[
              { key: 'total', label: t('projects.workspace.total'), format: (v) => formatNumber(v, lang) },
              { key: 'qualified', label: t('projects.workspace.qualified'), format: (v) => formatNumber(v, lang) },
              { key: 'won', label: t('projects.workspace.won'), format: (v) => formatNumber(v, lang) },
              { key: 'rate', label: t('projects.workspace.conversion'), format: (v) => `${v}%`, additive: false },
            ]}
          />
        </CardBody>
      )}
    </Card>
  )
}

/* ------------------------------------------------------------- automations */

export function ProjectAutomations({ projectId }: { projectId: string }) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const allowed = can.seeAllLeads(user)

  const { data, isLoading } = useQuery({
    queryKey: ['automation-rules'],
    queryFn: fetchRules,
    // Rules act on everybody's leads, so only people who can see everybody's
    // leads may read them; the API refuses the rest and the tab says so.
    enabled: allowed,
  })

  if (!allowed) {
    return (
      <Card>
        <CardBody><p className="t-caption">{t('projects.workspace.automationsRestricted')}</p></CardBody>
      </Card>
    )
  }

  if (isLoading) return <Skeleton className="h-32" />

  const rules = data?.rules ?? []

  /*
   * A rule belongs to a project when it says so in its conditions. The rest
   * apply to every project, and are counted rather than listed: a project page
   * that named twelve workspace-wide rules would bury the one written for it.
   */
  const scoped = rules.filter((rule) =>
    flatConditions(rule.conditions).some(
      (condition) =>
        condition.field === 'project_id' &&
        [condition.value].flat().map(String).includes(projectId),
    ),
  )

  const general = rules.filter((rule) => !scoped.includes(rule) && rule.is_enabled).length

  return (
    <div className="space-y-3">
      <AutomationPackCard projectId={projectId} />
      <Card>
        <CardHeader
          title={t('projects.workspace.automationsTitle')}
          description={t('projects.workspace.automationsGeneral', { count: general })}
          action={
            can.has(user, 'automation.view') ? <Link to="/automation" className="t-small text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center">
              {t('projects.workspace.manageRules')}
            </Link> : undefined
          }
        />
        <CardBody>
          {scoped.length === 0 ? (
            <p className="t-caption" data-testid="project-rules-empty">{t('projects.workspace.noScopedRules')}</p>
          ) : (
            <BoardGrid as="ul" min="16rem" testId="project-rules" className="list-none p-0">
              {scoped.map((rule) => (
                <BoardCard
                  key={rule.id}
                  as="li"
                  testId={`project-rule-${rule.id}`}
                  title={rule.name}
                  icon={Zap}
                  tone={rule.is_enabled ? 'good' : 'neutral'}
                  what={<Badge tone={rule.is_enabled ? 'success' : 'neutral'}>{rule.is_enabled ? t('projects.workspace.ruleOn') : t('projects.workspace.ruleOff')}</Badge>}
                  decision={rule.is_enabled ? t('projects.workspace.ruleOn') : t('projects.workspace.ruleOff')}
                />
              ))}
            </BoardGrid>
          )}
        </CardBody>
      </Card>
    </div>
  )
}

/* -------------------------------------------------------------- activities */

export function ProjectActivities({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation()

  const { data, isLoading } = useQuery({
    queryKey: ['project-activity', projectId],
    queryFn: () => fetchProjectActivity(projectId),
  })

  if (isLoading) return <Skeleton className="h-40" />

  const activities = data ?? []

  return (
    <Card>
      <CardHeader title={t('projects.workspace.activitiesTitle')} />
      {activities.length === 0 ? (
        <EmptyState title={t('projects.workspace.noActivity')} />
      ) : (
        <CardBody>
          <BoardGrid as="ul" min="17rem" testId="project-activity" className="list-none p-0">
            {activities.map((activity) => {
              const label = t(`activity.${activity.type}`, { defaultValue: activity.type })

              return (
                <BoardCard
                  key={activity.id}
                  as="li"
                  testId={`project-activity-${activity.id}`}
                  tone={activity.automated ? 'brand' : 'neutral'}
                  icon={activity.automated ? Bot : undefined}
                  title={label}
                  subtitle={activity.lead?.name}
                  figure={<span className="text-[0.8125rem] font-semibold">{formatRelative(activity.at, i18n.language)}</span>}
                  what={activity.automated ? t('projects.workspace.automated') : activity.by || '—'}
                  decision={activity.lead ? t('projects.open') : '—'}
                  foot={activity.lead ? <Link to={`/leads/${activity.lead.id}`} className="text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center">{activity.lead.name}</Link> : undefined}
                />
              )
            })}
          </BoardGrid>
        </CardBody>
      )}
    </Card>
  )
}

/* ----------------------------------------------------------------- reports */

export function ProjectReports({ projectId }: { projectId: string }) {
  const { t } = useTranslation()

  return (
    <div className="space-y-3">
      <ProjectNumbers projectId={projectId} />
      <BoardGrid min="20rem">
        <BoardCard
          testId="project-reports-open"
          tone="brand"
          icon={FileText}
          title={t('projects.workspace.openReports')}
          what={t('projects.workspace.reportsHint')}
          decision={t('projects.workspace.openReports')}
          foot={<Link to="/reports" className="text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center">{t('projects.workspace.openReports')}</Link>}
        />
      </BoardGrid>
    </div>
  )
}

/* ------------------------------------------------------------ integrations */

export function ProjectIntegrations({ projectId }: { projectId: string }) {
  const { t } = useTranslation()

  const platforms = useQuery({
    queryKey: ['project-platforms', projectId],
    queryFn: () => fetchProjectReport(projectId, 'platform'),
  })

  if (platforms.isLoading) return <Skeleton className="h-32" />

  const rows = platforms.data?.rows ?? []

  return (
    <Card>
      <CardHeader
        title={t('projects.workspace.integrationsTitle')}
        description={t('projects.workspace.integrationsHint')}
        action={
          <Link to="/integrations" className="t-small text-[var(--brand)] hover:underline inline-flex min-h-7 min-w-7 items-center">
            {t('projects.workspace.manageSources')}
          </Link>
        }
      />
      <CardBody>
        {rows.length === 0 ? (
          <div data-testid="project-sources-empty"><EmptyState className="py-8" icon={<Plug className="size-6" />} title={t('projects.workspace.noSources')} next={{ label: t('projects.tabs.integrations'), to: '/integrations' }} /></div>
        ) : (
          <BoardGrid as="ul" min="14rem" testId="project-sources" className="list-none p-0">
            {rows.map((row) => (
              <BoardCard
                key={row.key}
                as="li"
                testId={`project-source-${row.key}`}
                title={t(`platforms.${row.label}`, { defaultValue: row.label })}
                icon={Plug}
                tone={row.total > 0 ? 'good' : 'neutral'}
                figure={formatNumber(row.total)}
                what={<span className="t-caption tabular">{t('projects.workspace.leadsFrom', { count: row.total })}</span>}
                decision={row.conversion_rate === null ? '—' : `${t('projects.workspace.conversion')} ${row.conversion_rate}%`}
              />
            ))}
          </BoardGrid>
        )}
      </CardBody>
    </Card>
  )
}
