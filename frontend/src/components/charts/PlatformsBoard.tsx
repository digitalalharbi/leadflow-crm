import { useMemo } from 'react'
import { useTranslation } from 'react-i18next'
import { RankedRingBoard, type RankedRow } from '@/components/boards'
import { formatNumber } from '@/lib/format'
import type { CampaignQualityRow } from '@/types/api'
import { OTHER, SERIES } from './palette'

const MEASURES = ['leads', 'qualified', 'appointments', 'won'] as const

/**
 * Each advertising platform on the shared ring and ranked board: its leads, qualified leads,
 * appointments and won deals, summed over its campaigns. Switch the measure with the chips;
 * the ring shows each platform's share of that measure.
 */
export function PlatformsBoard({ rows, testId = 'platforms-board' }: { rows: CampaignQualityRow[]; testId?: string }) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language

  const ranked = useMemo<RankedRow[]>(() => {
    const totals = new Map<string, Record<(typeof MEASURES)[number], number>>()

    for (const row of rows) {
      const current = totals.get(row.platform) ?? { leads: 0, qualified: 0, appointments: 0, won: 0 }

      for (const measure of MEASURES) current[measure] += row[measure]
      totals.set(row.platform, current)
    }

    return [...totals.entries()]
      .toSorted((a, b) => b[1].leads - a[1].leads)
      .map(([platform, values], index) => ({
        key: platform,
        label: t(`platforms.${platform}`, { defaultValue: platform }),
        color: SERIES[index] ?? OTHER,
        values,
      }))
  }, [rows, t])

  return (
    <div className="px-5 pb-2" data-testid={testId}>
      <RankedRingBoard
        rows={ranked}
        initialMetric="leads"
        metrics={MEASURES.map((key) => ({ key, label: t(`campaignQuality.${key}`), format: (v: number) => formatNumber(v, lang) }))}
        testId={`${testId}-ring`}
      />
    </div>
  )
}
