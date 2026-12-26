import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Tabs } from '@/components/ui'
import type { BoardFilters } from '@/features/reportBoards'
import type { MarketingGroup } from '@/features/reportShares'
import { ReportBoards } from './ReportBoards'
import { MarketingSalesSection } from './ChainSections'
import { CampaignAdviceList } from './CampaignAdviceList'

const GROUPS: MarketingGroup[] = ['platform', 'project', 'company']

/**
 * Marketing and sales on one page: what was spent, and what it became. Grouped the way the business is organised — platform,
 * project, company — and every group is the sum of its campaigns, so the holding's number and the campaign's can never
 * disagree. Drawn from the `marketing_sales` section a live or saved report carries, with the screen's filters applied on
 * the server.
 */
export function MarketingSalesTab({ filters }: { filters: BoardFilters }) {
  const { t } = useTranslation()
  const [group, setGroup] = useState<MarketingGroup>('platform')

  return (
    <div className="space-y-3">
      <CampaignAdviceList range={{ date_from: filters.date_from, date_to: filters.date_to }} />
      <Tabs testId="marketing-group" value={group} onChange={setGroup} items={GROUPS.map((key) => ({ key, label: t(`marketingSales.by.${key}`) }))} />
      <ReportBoards sections={['marketing_sales']} filters={{ ...filters, group, compare: filters.compare ?? true }} hasData={(d) => (d.marketing_sales?.sources.rows.length ?? 0) > 0 || (d.marketing_sales?.rows.length ?? 0) > 0} testId="marketing-boards">
        {(ctx) => <MarketingSalesSection ctx={ctx} drill />}
      </ReportBoards>
    </div>
  )
}
