import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { ChartCard, IngestionChart, IngestionSources } from '@/components/charts'
import { Drawer } from '@/components/ui'
import { fetchIngestion } from '@/features/ingestion'
import { formatNumber } from '@/lib/format'

/** What came in, day by day, and which source it came through; opened by the "received" indicator. Counts duplicates where they arrive. */
export function IntakeDrawer({ open, days, onClose }: { open: boolean; days: number; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const { data, isLoading } = useQuery({ queryKey: ['ingestion', days], queryFn: () => fetchIngestion(days), enabled: open })
  const summary = data?.summary
  if (!open) return null

  const empty = !isLoading && (summary?.total ?? 0) === 0

  return (
    <Drawer open={open} onClose={onClose} title={t('icmd.header.received', { n: days })} size="lg" testId="intake-drawer">
      <ChartCard
        title={t('charts.ingestion.title')}
        height={200}
        loading={isLoading}
        empty={empty}
        emptyMessage={t('charts.ingestion.empty')}
        testId="ingestion-card"
        table={data?.daily && { head: [t('charts.journey.when'), t('charts.ingestion.accepted'), t('charts.ingestion.duplicates')], rows: data.daily.map((day) => [day.date, day.accepted, day.duplicates]) }}
        footer={summary && summary.total > 0 ? (
          <div className="flex flex-wrap items-baseline gap-x-6 gap-y-1">
            <span className="t-caption">{t('charts.ingestion.total')} <span className="tabular t-body font-medium" dir="ltr">{formatNumber(summary.total, i18n.language)}</span></span>
            <span className="t-caption">{t('charts.ingestion.duplicateRate')} <span className="tabular t-body font-medium" dir="ltr">{summary.duplicate_rate === null ? t('charts.ingestion.noRate') : `${summary.duplicate_rate}%`}</span></span>
          </div>
        ) : undefined}
      >
        <div className="space-y-2">
          <IngestionChart days={data?.daily ?? []} />
          {data && data.by_provider.length > 0 && (
            <div className="border-t border-[var(--color-line)] pt-3">
              <p className="t-card-title flex items-center gap-1 px-5 pb-2">{t('charts.ingestion.sources')}<Hint text={t('charts.ingestion.sourcesHint')} /></p>
              <IngestionSources sources={data.by_provider} />
            </div>
          )}
        </div>
      </ChartCard>
    </Drawer>
  )
}
