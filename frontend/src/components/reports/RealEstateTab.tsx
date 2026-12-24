import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { ErrorState, Skeleton } from '@/components/ui'
import { fetchRealEstateReport } from '@/features/reportShares'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { RealEstateBody } from './RealEstateSection'

/** The real-estate report on the analytics screen: the same component a live or saved report draws, fed by the same server code. */
export function RealEstateTab({ dateFrom, dateTo, projectId, source, ownerId }: { dateFrom?: string; dateTo?: string; projectId?: string; source?: string; ownerId?: string }) {
  const { t, i18n } = useTranslation()
  const params = { from: dateFrom, to: dateFrom && dateTo ? dateTo : undefined, days: dateFrom ? undefined : 30, project_id: projectId || undefined, source: source || undefined, owner_id: ownerId || undefined }
  const query = useQuery({ queryKey: ['real-estate-report', params], queryFn: () => fetchRealEstateReport(params) })

  if (query.isError) return <ErrorState message={t('common.loadFailed')} onRetry={() => query.refetch()} />
  if (!query.data) return <Skeleton className="h-64 w-full" />

  const currency = query.data.report.currency

  return <RealEstateBody d={query.data.real_estate} ctx={{ money: (v) => formatMoneyCompact(v ?? null, currency, i18n.language), num: (v) => formatNumber(v, i18n.language) }} />
}
