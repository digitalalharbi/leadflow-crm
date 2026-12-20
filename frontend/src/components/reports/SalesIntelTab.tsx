import { useQuery } from '@tanstack/react-query'
import { Info } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ErrorState, Skeleton } from '@/components/ui'
import { Hint } from '@/components/boards'
import { fetchSalesIntelligence, type SharedReportData } from '@/features/reportShares'
import { AutomationShareSection, LossReasonsSection, SalesBreakdownSection, SalesIntelSection } from './SalesIntelSections'
import { useReportCtx } from './ReportSections'

/**
 * Sales intelligence on the analytics screen. The same four components a live or a saved report draws, over the same
 * payload shape, fed by the same server code — so a figure here is the figure in a report, and the filters above (period,
 * project, source, owner) are applied on the server, not by hiding rows.
 */
export function SalesIntelTab({ dateFrom, dateTo, projectId, source, ownerId }: { dateFrom?: string; dateTo?: string; projectId?: string; source?: string; ownerId?: string }) {
  const { t } = useTranslation()
  const params = { from: dateFrom, to: dateFrom && dateTo ? dateTo : undefined, days: dateFrom ? undefined : 30, project_id: projectId || undefined, source: source || undefined, owner_id: ownerId || undefined }
  const query = useQuery({ queryKey: ['sales-intelligence', params], queryFn: () => fetchSalesIntelligence(params) })

  if (query.isError) return <ErrorState message={t('common.loadFailed')} onRetry={() => query.refetch()} />
  if (!query.data) return <Skeleton className="h-64 w-full" />

  return <IntelBody data={query.data} />
}

function IntelBody({ data }: { data: NonNullable<ReturnType<typeof useQuery<Awaited<ReturnType<typeof fetchSalesIntelligence>>>>['data']> }) {
  const { t } = useTranslation()
  // The report components read the live-report shape; this is that shape, with only the intelligence sections in it.
  const shaped = {
    report: { name: '', template: 'management', days: 0, from: data.report.from, to: data.report.to, generated_at: '', currency: data.report.currency, compare: data.report.compare, refresh_seconds: 0, previous: data.report.previous ?? undefined },
    sections: ['sales_intel', 'sales_breakdown', 'loss_reasons', 'automation_share'],
    workspace: { name: null, color: null, logo_url: null },
    sales_intel: data.sales_intel, sales_breakdown: data.sales_breakdown, loss_reasons: data.loss_reasons, automation_share: data.automation_share,
  } as SharedReportData
  const ctx = useReportCtx(shaped)

  return (
    <div className="space-y-3" data-testid="sales-intel-tab">
      {!data.report.costs && (
        <p className="t-caption flex items-center gap-1" data-testid="sales-intel-costs-off"><Info className="size-3.5" aria-hidden />{t('reportView.intel.costsOff')}<Hint text={t('reportView.intel.costsOff')} /></p>
      )}
      <SalesIntelSection ctx={ctx} />
      <div className="grid min-w-0 gap-3 lg:grid-cols-2">
        <SalesBreakdownSection ctx={ctx} />
        <LossReasonsSection ctx={ctx} />
      </div>
      <AutomationShareSection ctx={ctx} />
    </div>
  )
}
