import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Tabs } from '@/components/ui'
import type { BoardFilters } from '@/features/reportBoards'
import type { QualityLevel } from '@/features/reportShares'
import { ReportBoards } from './ReportBoards'
import { QualitySection } from './ChainSections'

const LEVELS: QualityLevel[] = ['source', 'platform', 'campaign', 'ad_set', 'ad', 'creative']

/**
 * Source → platform → campaign → ad set → ad → creative: the whole chain at one level, on the shared boards and the
 * numbers a live or a saved report carries (`quality` section). The screen's filters and the level are applied on the
 * server; the levels add up to the same totals, so drilling down never changes the story.
 */
export function QualityTab({ filters }: { filters: BoardFilters }) {
  const { t } = useTranslation()
  const [level, setLevel] = useState<QualityLevel>('source')

  return (
    <div className="space-y-3">
      <Tabs testId="quality-level" value={level} onChange={setLevel} items={LEVELS.map((k) => ({ key: k, label: t(`qualityReport.level.${k}`) }))} />
      <ReportBoards sections={['quality']} filters={{ ...filters, level, compare: filters.compare ?? true }} hasData={(d) => (d.quality?.rows.length ?? 0) > 0} testId="quality-boards">
        {(ctx) => <QualitySection ctx={ctx} />}
      </ReportBoards>
    </div>
  )
}
