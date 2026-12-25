import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { UserRound } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Card, CardBody, EmptyState, Skeleton } from '@/components/ui'
import { VisitCard } from '@/components/visits/VisitCard'
import { fetchProjectVisits } from '@/features/visits'

/** The visits of one project, each with the moves the workflow allows. Same card as the visits screen. */
export function ProjectVisits({ projectId }: { projectId: string }) {
  const { t } = useTranslation()
  const { data, isLoading } = useQuery({ queryKey: ['visits', 'project', projectId], queryFn: () => fetchProjectVisits(projectId) })

  if (isLoading) return <Skeleton className="h-40" />

  const visits = data?.data ?? []

  if (visits.length === 0) {
    return (
      <div data-testid="project-visits-empty">
        <EmptyState className="py-8" title={t('projects.workspace.noVisits')} next={{ label: t('projects.workspace.openVisits'), to: '/visits' }} />
      </div>
    )
  }

  return (
    <Card>
      <CardBody>
        <BoardGrid min="20rem" testId="project-visits">
          {visits.map((visit) => <VisitCard key={visit.id} visit={visit} />)}
        </BoardGrid>
      </CardBody>
    </Card>
  )
}

/** Who works the project. An empty team means anybody, so it says that instead of showing nothing. */
export function ProjectTeam({ projectId, team }: { projectId: string; team: { id: string; name: string }[] | undefined }) {
  const { t } = useTranslation()

  if (!team || team.length === 0) {
    return (
      <div data-testid="project-team-empty">
        <EmptyState className="py-8" title={t('projects.workspace.teamAnybody')} next={{ label: t('projects.workspace.openUsers'), to: '/users' }} />
      </div>
    )
  }

  return (
    <Card>
      <CardBody>
        <BoardGrid min="15rem" testId="project-team" as="ul" className="list-none p-0">
          {team.map((member) => (
            <BoardCard
              key={member.id}
              as="li"
              testId={`team-${member.id}`}
              icon={UserRound}
              title={member.name}
              what={t('projects.workspace.teamMember')}
              decision={t('projects.workspace.teamLeads')}
              foot={<Link to={`/leads?project_id=${projectId}&assigned_to=${member.id}`} className="inline-flex min-h-7 min-w-7 items-center text-[var(--brand)] hover:underline">{t('projects.workspace.teamLeads')}</Link>}
            />
          ))}
        </BoardGrid>
      </CardBody>
    </Card>
  )
}
