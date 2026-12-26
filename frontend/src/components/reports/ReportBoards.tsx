import type { ReactNode } from 'react'
import { BarChart3 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { useReportBoards, type BoardFilters, type BoardSection } from '@/features/reportBoards'
import type { SharedReportData } from '@/features/reportShares'
import { useReportCtx, type Ctx } from './ReportSections'

/**
 * One analytics tab drawn by the sections a live or a saved report draws, over the same payload, built by the same server
 * code. A figure on this tab is the figure in a link; the filters above are applied on the server.
 *
 * `hasData` says whether the payload has anything to draw, so an empty period reads as one empty state, not as boards of zeros.
 */
export function ReportBoards({ sections, filters, hasData, children, testId }: {
  sections: BoardSection[]
  filters: BoardFilters
  hasData: (data: SharedReportData) => boolean
  children: (ctx: Ctx) => ReactNode
  testId: string
}) {
  const { t } = useTranslation()
  const query = useReportBoards(sections, filters)

  if (query.isError) return <ErrorState message={t('common.loadFailed')} onRetry={() => void query.refetch()} />
  if (!query.data) return <Skeleton className="h-64 w-full" />

  return <Body data={query.data} projectId={filters.project_id} hasData={hasData} testId={testId}>{children}</Body>
}

function Body({ data, projectId, hasData, children, testId }: { data: SharedReportData; projectId?: string; hasData: (data: SharedReportData) => boolean; children: (ctx: Ctx) => ReactNode; testId: string }) {
  const { t } = useTranslation()
  const ctx = useReportCtx(data, projectId)

  if (!hasData(data)) return <EmptyState icon={<BarChart3 className="size-6" />} title={t('campaignQuality.empty')} />

  return <div className="space-y-3" data-testid={testId}>{children(ctx)}</div>
}
