import { useTranslation } from 'react-i18next'
import { RankedRingBoard, type RankedRow } from '@/components/boards'
import { formatNumber } from '@/lib/format'
import { OTHER, SERIES } from './palette'
import type { DriverRow } from './ConversionDriversChart'

/**
 * Conversion drivers on the shared ring and ranked board: how many leads sit in each band, how many
 * were won, and the win rate. The win rate is a rate, so the ring never adds it up; a band with no
 * leads has no rate and shows a dash, never a zero.
 */
export function DriversBoard({ rows, label, testId }: {
  rows: DriverRow[]
  label: (key: string) => string
  testId: string
}) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language

  const ranked: RankedRow[] = rows.map((row, index) => ({
    key: row.key,
    label: label(row.key),
    color: SERIES[index] ?? OTHER,
    values: { leads: row.leads, won: row.won, win_rate: row.win_rate },
  }))

  return (
    <div className="px-5 pb-2" data-testid={testId}>
      <RankedRingBoard
        rows={ranked}
        initialMetric="leads"
        metrics={[
          { key: 'leads', label: t('campaignQuality.leads'), format: (v) => formatNumber(v, lang) },
          { key: 'won', label: t('campaignQuality.won'), format: (v) => formatNumber(v, lang) },
          { key: 'win_rate', label: t('charts.drivers.winRate'), format: (v) => `${formatNumber(v, lang)}%`, additive: false },
        ]}
        testId={`${testId}-board`}
      />
    </div>
  )
}
