import { ProjectEditor } from '@/components/projects/ProjectEditor'
import { ProjectTeam, ProjectVisits } from '@/components/projects/ProjectVisitsTeam'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useDocumentTitle } from '@/lib/brand'
import { ExternalLink, GitBranch, GitMerge, GitPullRequest, Rocket, Tag } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ProjectLiveReports } from '@/components/projects/ProjectLiveReports'
import { ApiError, apiGet } from '@/lib/api'
import { can, useAuth } from '@/stores/auth'
import { sees } from '@/lib/permissions'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { useDevelopmentFeed } from '@/hooks/useLiveFeed'
import { formatLastSeen } from '@/lib/format'
import {
  Badge, BoardCard, BoardGrid, Button, Card, CardBody, CardHeader, EmptyState, ErrorState, Input,
  PageHeader, Skeleton, Tabs,
} from '@/components/ui'
import {
  fetchDevelopment, fetchRepositories, linkRepository, syncGitHub,
  type DevelopmentActivity, type DevelopmentDeployment, type DevelopmentRun,
} from '@/features/development'
import { ProjectLeadSources } from '@/components/projects/ProjectLeadSources'
import { ProjectAcquisition } from '@/components/projects/ProjectAcquisition'
import { ProjectFiles } from '@/components/projects/ProjectFiles'
import { ProjectQuestions } from '@/components/projects/ProjectQuestions'
import { ProjectUnits } from '@/components/projects/ProjectUnits'
import {
  ProjectActivities, ProjectAutomations, ProjectCampaigns, ProjectIntegrations,
  ProjectContextStrip, ProjectLeads, ProjectNumbers, ProjectReports,
} from '@/components/projects/ProjectWorkspace'
import type { Project } from '@/types/api'

/**
 * One project, and what is happening to it.
 *
 * Two tabs today and no pretend ones: what the project is, and what its code is
 * doing. A row of tabs that mostly lead to "coming soon" teaches people not to
 * click tabs.
 */
/**
 * The project's workspace, in the order somebody works through it: the numbers,
 * the people, the material, where the leads come from, what acts on them, what
 * happened, how it is going — and, last, how the thing is being built, which is
 * for a different reader and was the only tab there was.
 */
const TABS = [
  'overview', 'leads', 'sources', 'units', 'files', 'questions', 'campaigns', 'acquisition', 'automations',
  'visits', 'team', 'settings', 'activities', 'reports', 'integrations', 'development',
] as const

type ProjectTab = (typeof TABS)[number]

export function ProjectDetailPage() {
  const { id = '' } = useParams()
  const { t } = useTranslation()
  /*
   * Overview, which is both the first tab in the row and the one this screen is
   * about. It opened on Development — a convenience from the week that view was
   * built, left in: a sales manager clicking a project landed on repositories,
   * CI runs and deployments, with the tab row pointing at the tab they were not
   * on.
   */
  // The tab can be linked to — the automation pack points at files and questions.
  const [searchParams] = useSearchParams()
  const linked = searchParams.get('tab') as ProjectTab | null
  const user = useAuth((s) => s.user)
  // Acquisition is the tracking screens, in the project: for those who hold them.
  // A tab whose data the server would refuse this person is not offered: the permission each one reads is the one
  // the server's route table asks for (units: properties, questions and automations: automation, links: tracking).
  const needs: Partial<Record<ProjectTab, string>> = {
    sources: 'tracking.view', acquisition: 'tracking.view', units: 'properties.view', questions: 'automation.view', automations: 'automation.view', settings: 'projects.edit',
  }
  // The built-in rep role is not on the matrix: the server lets a rep read the questions of a project (never write them).
  const rep = user?.role === 'sales' && !user.access_role
  // A company without units (a general business) has no units tab.
  const tabs = TABS.filter((key) => (key !== 'units' || sees(user, 'field.property_type')) && (!needs[key] || can.has(user, needs[key] as string) || (key === 'questions' && rep)))
  const [tab, setTab] = useState<ProjectTab>(linked && (tabs as readonly string[]).includes(linked) ? linked : 'overview')

  const { data: project, dataUpdatedAt } = useQuery({
    queryKey: ['project', id],
    queryFn: () => apiGet<{ project: Project }>(`/projects/${id}`).then((r) => r.project),
  })
  // The tab reads `<project> — مهتم`.
  useDocumentTitle(project?.name ?? null)

  return (
    <>
      <LastUpdated at={dataUpdatedAt || undefined} />
      <PageHeader
        title={project?.name ?? t('projects.title')}
        subtitle={[project?.location, project?.developer_name].filter(Boolean).join(' · ') || undefined}
        actions={project ? <Badge tone={project.status === 'active' ? 'success' : project.status === 'paused' ? 'warning' : 'neutral'}>{t(`projects.status.${project.status}`, { defaultValue: project.status })}</Badge> : undefined}
      />

      <Tabs
        className="mb-3"
        testId="project-tabs"
        value={tab}
        onChange={setTab}
        items={tabs.map((key) => ({ key, label: t(`projects.tabs.${key}`) }))}
      />

      {tab !== 'overview' && tab !== 'development' && <ProjectContextStrip projectId={id} />}

      {tab === 'overview' && (
        <div className="space-y-3">
          <ProjectNumbers projectId={id} />

        </div>
      )}

      {tab === 'leads' && <ProjectLeads projectId={id} />}
      {tab === 'sources' && project && <ProjectLeadSources projectId={id} projectName={project.name} />}
      {tab === 'units' && <ProjectUnits projectId={id} />}
      {tab === 'files' && <ProjectFiles projectId={id} />}
      {tab === 'questions' && <ProjectQuestions projectId={id} />}
      {tab === 'campaigns' && <ProjectCampaigns projectId={id} />}
      {tab === 'acquisition' && <ProjectAcquisition projectId={id} />}
      {tab === 'automations' && <ProjectAutomations projectId={id} />}
      {tab === 'visits' && <ProjectVisits projectId={id} />}
      {tab === 'team' && <ProjectTeam projectId={id} team={project?.team} />}
      {tab === 'settings' && project && <ProjectEditor key={project.id} project={project} variant="inline" />}
      {tab === 'activities' && <ProjectActivities projectId={id} />}
      {tab === 'reports' && <div className="space-y-3">{can.has(user, 'reports_share.view') && <ProjectLiveReports projectId={id} projectName={project?.name ?? ''} />}<ProjectReports projectId={id} /></div>}
      {tab === 'integrations' && <ProjectIntegrations projectId={id} />}
      {tab === 'development' && <Development projectId={id} />}
    </>
  )
}

/**
 * The development view.
 *
 * Five questions, in the order a project manager asks them: is this wired up,
 * is the build green, did it reach the server, what version is live, and what
 * changed. Anything that does not answer one of them is noise that makes the
 * five harder to find — which is why this is not a GitHub dashboard.
 */
function Development({ projectId }: { projectId: string }) {
  useDevelopmentFeed()
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['development', projectId],
    queryFn: () => fetchDevelopment(projectId),
  })

  const sync = useMutation({
    mutationFn: () => syncGitHub(data?.repository?.id),
    onSuccess: () => toast(t('development.sweepQueued'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <Skeleton className="h-64" />
  if (isError) return <ErrorState message={translateError(error)} onRetry={error instanceof ApiError && error.status === 404 ? undefined : () => void refetch()} back={{ to: '/projects', label: t('nav.projects') }} />

  if (!data?.repository) {
    return <LinkRepository projectId={projectId} onLinked={() => void queryClient.invalidateQueries({ queryKey: ['development', projectId] })} />
  }

  const repository = data.repository

  return (
    <div className="space-y-4">
      <Card>
        <CardHeader
          title={repository.full_name}
          action={
            <div className="flex items-center gap-2">
              {can.manageProjects(user) && (
                <Button variant="outline" size="sm" loading={sync.isPending} onClick={() => sync.mutate()}>
                  {t('development.sync')}
                </Button>
              )}
              <a
                href={repository.url}
                target="_blank"
                rel="noreferrer noopener"
                className="t-small inline-flex items-center gap-1 hover:underline"
              >
                GitHub <ExternalLink className="size-3.5" />
              </a>
            </div>
          }
        />
        <CardBody>
          <div className="flex flex-wrap items-center gap-3">
            <ReadinessBadge readiness={repository.readiness} />
            <span className="t-caption inline-flex items-center gap-1">
              <GitBranch className="size-3.5" />
              <bdi dir="ltr">{repository.production_branch ?? repository.default_branch}</bdi>
            </span>
            {repository.develop_branch && (
              <span className="t-caption inline-flex items-center gap-1">
                <GitBranch className="size-3.5" />
                <bdi dir="ltr">{repository.develop_branch}</bdi>
              </span>
            )}
            <span className="t-caption">
              {repository.last_webhook_at
                ? t('development.lastHeard', { when: formatLastSeen(repository.last_webhook_at, i18n.language) })
                : t('development.neverHeard')}
            </span>
          </div>
        </CardBody>
      </Card>

      <div className="grid gap-4 lg:grid-cols-3">
        <RunCard title={t('development.staging')} run={data.ci?.staging ?? null} />
        <RunCard title={t('development.production')} run={data.ci?.production ?? null} />
        <ReleaseCard release={data.release ?? null} />
      </div>

      {(data.deployments ?? []).length > 0 && (
        <Card>
          <CardHeader title={t('development.deployments')} />
          <CardBody>
            <BoardGrid as="ul" min="14rem" testId="deployments">
              {data.deployments?.map((deployment) => (
                <DeploymentRow key={deployment.environment} deployment={deployment} />
              ))}
            </BoardGrid>
          </CardBody>
        </Card>
      )}

      <Card>
        <CardHeader title={t('development.pullRequests')} />
        {(data.pull_requests ?? []).length === 0 ? (
          <CardBody>
            <p className="t-caption">{t('development.noPullRequests')}</p>
          </CardBody>
        ) : (
          <CardBody>
            <BoardGrid min="18rem" testId="pull-requests">
              {data.pull_requests?.map((pr) => (
                <BoardCard
                  key={pr.number}
                  testId={`pr-${pr.number}`}
                  title={`#${pr.number} ${pr.title}`}
                  subtitle={`${pr.head_branch} → ${pr.base_branch}`}
                  what={t(`development.readiness.${pr.readiness}`)}
                  decision={t(`development.next.${pr.readiness}`)}
                  icon={GitPullRequest}
                  tone={PR_BOARD_TONE[pr.readiness] ?? 'neutral'}
                  whatTestId={`pr-${pr.number}-readiness`}
                  foot={<a href={pr.url} target="_blank" rel="noreferrer noopener" className="t-caption inline-flex items-center gap-1 hover:underline" data-testid={`pr-${pr.number}-link`}>GitHub <ExternalLink className="size-3.5" /></a>}
                  meta={<bdi dir="ltr">{pr.author ?? '—'}</bdi>}
                />
              ))}
            </BoardGrid>
          </CardBody>
        )}
      </Card>

      <Card>
        <CardHeader title={t('development.activity')} />
        <CardBody>
          {(data.activity ?? []).length === 0 ? (
            <p className="t-caption">{t('development.noActivity')}</p>
          ) : (
            <ol className="space-y-3" data-testid="development-activity">
              {data.activity?.map((row) => (
                <ActivityRow key={row.id} row={row} />
              ))}
            </ol>
          )}
        </CardBody>
      </Card>
    </div>
  )
}

const PR_BOARD_TONE: Record<string, 'good' | 'warn' | 'bad' | 'neutral'> = {
  ready_to_merge: 'good', merged: 'good', ci_failed: 'bad', changes_requested: 'warn', waiting_on_ci: 'neutral', draft: 'neutral', closed: 'neutral', open: 'neutral',
}

function ReadinessBadge({ readiness }: { readiness: { state: string; reasons: string[] } }) {
  const { t } = useTranslation()

  return (
    <Badge
      tone={readiness.state === 'ready' ? 'success' : readiness.state === 'partial' ? 'warning' : 'danger'}
      testId="repository-readiness"
    >
      {t(`development.repoState.${readiness.state}`)}
      {readiness.reasons.length > 0 && (
        <span className="opacity-80">
          {' '}· {readiness.reasons.map((reason) => t(`development.reason.${reason}`, { defaultValue: reason })).join('، ')}
        </span>
      )}
    </Badge>
  )
}

function RunCard({ title, run }: { title: string; run: DevelopmentRun | null }) {
  const { t, i18n } = useTranslation()

  return (
    <Card>
      <CardHeader title={title} />
      <CardBody>
        {!run ? (
          <p className="t-caption">{t('development.noRuns')}</p>
        ) : (
          <div className="space-y-1.5">
            <Badge tone={RUN_TONE[run.outcome] ?? 'neutral'} testId={`run-${title}`}>
              {t(`development.outcome.${run.outcome}`)}
            </Badge>
            <p className="t-small font-medium">{run.name}</p>
            <p className="t-caption">
              {run.completed_at ? formatLastSeen(run.completed_at, i18n.language) : '—'}
            </p>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

const RUN_TONE: Record<string, 'success' | 'danger' | 'warning' | 'neutral' | 'info'> = {
  passed: 'success',
  failed: 'danger',
  running: 'info',
  queued: 'info',
  cancelled: 'neutral',
  // Not success. A skipped job reports success and shipped nothing — the exact
  // shape of the pipeline that showed green while the server was untouched.
  skipped: 'warning',
  unknown: 'neutral',
}

function ReleaseCard({ release }: { release: { tag: string; name: string | null; url: string; published_at: string | null } | null }) {
  const { t, i18n } = useTranslation()

  return (
    <Card>
      <CardHeader title={t('development.release')} />
      <CardBody>
        {!release ? (
          <p className="t-caption">{t('development.noRelease')}</p>
        ) : (
          <div className="space-y-1.5">
            <a href={release.url} target="_blank" rel="noreferrer noopener" className="t-h3 inline-flex items-center gap-1.5 hover:underline">
              <Tag className="size-4" />
              <bdi dir="ltr">{release.tag}</bdi>
            </a>
            <p className="t-caption">
              {release.published_at ? formatLastSeen(release.published_at, i18n.language) : '—'}
            </p>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

/**
 * The row the whole feature exists for.
 *
 * `reported` and `verified` are shown as different things on purpose: GitHub's
 * success means the deploy job finished, and nobody has asked the application
 * whether it answers.
 */
function DeploymentRow({ deployment }: { deployment: DevelopmentDeployment }) {
  const { t, i18n } = useTranslation()

  return (
    <BoardCard
      as="li"
      testId={`deployment-card-${deployment.environment}`}
      title={deployment.environment}
      what={t(`development.truth.${deployment.truth}`)}
      decision={t(`development.deployNext.${deployment.truth}`)}
      icon={Rocket}
      tone={deployment.truth === 'verified' ? 'good' : deployment.truth === 'failed' ? 'bad' : 'warn'}
      whatTestId={`deployment-${deployment.environment}`}
      meta={deployment.at ? formatLastSeen(deployment.at, i18n.language) : '—'}
    />
  )
}

const ACTIVITY_ICON: Record<string, typeof GitMerge> = {
  pr_merged: GitMerge,
  pr_opened: GitPullRequest,
  pr_closed: GitPullRequest,
  released: Tag,
  deployed: Rocket,
  deploy_failed: Rocket,
}

function ActivityRow({ row }: { row: DevelopmentActivity }) {
  const { t, i18n } = useTranslation()
  const Icon = ACTIVITY_ICON[row.kind] ?? GitBranch

  return (
    <li className="flex items-start gap-3">
      <Icon className="mt-0.5 size-4 shrink-0 text-[var(--color-ink-muted)]" />
      <div className="min-w-0">
        <p className="t-small">
          <span className="font-medium">{t(`development.kind.${row.kind}`)}</span>{' '}
          {row.url ? (
            <a href={row.url} target="_blank" rel="noreferrer noopener" className="hover:underline">
              {row.title}
            </a>
          ) : (
            row.title
          )}
        </p>
        <p className="t-caption">
          {[row.actor, row.ref, row.at ? formatLastSeen(row.at, i18n.language) : null]
            .filter(Boolean)
            .join(' · ')}
        </p>
      </div>
    </li>
  )
}

/** Nothing linked yet. */
function LinkRepository({ projectId, onLinked }: { projectId: string; onLinked: () => void }) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [search, setSearch] = useState('')

  const { data, isError } = useQuery({
    queryKey: ['github-repositories', search],
    queryFn: () => fetchRepositories(search),
    enabled: can.manageProjects(user),
    retry: false,
  })

  const link = useMutation({
    mutationFn: (fullName: string) => linkRepository(projectId, { full_name: fullName }),
    onSuccess: () => {
      toast(t('development.linked'), 'success')
      onLinked()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (!can.manageProjects(user)) {
    return <EmptyState title={t('development.notLinked')} body={t('development.notLinkedHint')} />
  }

  if (isError) {
    return (
      <EmptyState
        title={t('development.notConnected')}
        body={t('development.notConnectedHint')}
        actions={<Link to="/integrations" className="underline">{t('nav.integrations')}</Link>}
      />
    )
  }

  return (
    <Card>
      <CardHeader title={t('development.chooseRepository')} />
      <CardBody>
        <Input
          dir="ltr"
          label={t('common.search')}
          value={search}
          data-testid="repository-search"
          onChange={(event) => setSearch(event.target.value)}
        />

        <ul className="mt-3 space-y-1.5" data-testid="repository-choices">
          {data?.repositories.map((repository) => (
            <li key={repository.id} className="flex items-center justify-between gap-3">
              <span className="t-small">
                <bdi dir="ltr">{repository.full_name}</bdi>
              </span>
              <Button
                size="sm"
                variant="outline"
                loading={link.isPending}
                data-testid={`link-${repository.full_name}`}
                onClick={() => link.mutate(repository.full_name)}
              >
                {t('development.link')}
              </Button>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}
