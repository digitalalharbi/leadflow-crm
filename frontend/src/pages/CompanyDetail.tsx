import { useNavigate, useParams } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowUpLeft, Building, Flame, FolderKanban, Trophy, Users2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchCompanyProjects } from '@/features/companies'
import { useCompany } from '@/stores/company'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { HOME } from '@/lib/routes'
import { BoardCard, BoardGrid, Button, Card, EmptyState, ErrorState, MetricPill, PageHeader, Skeleton } from '@/components/ui'

/** One company inside the workspace: its projects as cards with their own numbers, and the door into the company. */
export function CompanyDetailPage() {
  const { t } = useTranslation()
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const select = useCompany((s) => s.select)
  const translateError = useApiError()
  const { data, isLoading, error, refetch } = useQuery({ queryKey: ['companies', 'detail', id], queryFn: () => fetchCompanyProjects(id), enabled: id !== '' })

  function enter() {
    select(id)
    void queryClient.invalidateQueries({ predicate: (query) => query.queryKey[0] !== 'companies' })
    navigate(HOME)
  }

  const company = data?.company
  const projects = data?.projects ?? []

  return (
    <div data-testid="company-detail">
      <PageHeader
        title={company?.name ?? t('company.title')}
        subtitle={company ? t('company.projectsCount', { count: projects.length }) : undefined}
        actions={
          <>
            <Button variant="ghost" onClick={() => navigate('/companies')} data-testid="company-back">{t('company.detailBack')}</Button>
            {company && (
              <Button variant="secondary" onClick={enter} data-testid="company-enter">
                {t('company.enter')}
                <ArrowUpLeft className="size-3.5 rtl:rotate-0 ltr:-scale-x-100" aria-hidden />
              </Button>
            )}
          </>
        }
      />
      {isLoading ? (
        <Skeleton className="h-40 w-full" />
      ) : error ? (
        <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} back={{ to: '/companies', label: t('company.detailBack') }} /></Card>
      ) : projects.length === 0 ? (
        <Card><EmptyState icon={<Building className="size-6" />} title={t('company.detailEmpty')} /></Card>
      ) : (
        <BoardGrid fill data-testid="company-projects">
          {projects.map((p) => (
            <BoardCard
              key={p.id}
              testId={`company-project-${p.id}`}
              title={p.name}
              icon={FolderKanban}
              tone={p.hot > 0 ? 'warn' : 'good'}
              figure={formatNumber(p.open)}
              share={p.conversion_rate}
              what={
                <div className="flex flex-wrap gap-1.5">
                  <MetricPill icon={Users2} label={t('company.open')} value={formatNumber(p.open)} />
                  <MetricPill icon={Flame} label={t('company.hot')} tone={p.hot > 0 ? 'warn' : 'neutral'} value={formatNumber(p.hot)} />
                  <MetricPill icon={Trophy} label={t('company.won')} tone={p.won > 0 ? 'good' : 'neutral'} value={formatNumber(p.won)} />
                  <MetricPill label={t('company.conversion')} value={p.conversion_rate === null ? null : `${formatNumber(p.conversion_rate)}%`} />
                </div>
              }
              decision={<span className="block min-w-0 truncate" title={p.location ?? undefined}>{p.location ?? '—'}</span>}
              foot={<Button size="sm" variant="secondary" onClick={() => navigate(`/projects/${p.id}`)} data-testid={`company-project-open-${p.id}`}>{t('company.detailOpen')}</Button>}
            />
          ))}
        </BoardGrid>
      )}
    </div>
  )
}
