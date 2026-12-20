import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { formatNumber } from '@/lib/format'
import { RankedRingBoard, type RankedRow } from '@/components/boards'
import type { ReportRow } from '@/types/api'
import { OTHER, SERIES } from './palette'

/**
 * Why deals are lost: the approved ring-and-ranked-list board, not a private set of bars.
 *
 * The leading reason is the problem, so it takes the danger colour; the rest are context and take the
 * fixed series colours, then the neutral one. The share is drawn by the board from the same counts, so
 * "budget" meaning 8% of losses and meaning 60% read as the different problems they are.
 */
export function LostReasonsChart({ rows }: { rows: ReportRow[] }) {
  const { t, i18n } = useTranslation()

  const ranked: RankedRow[] = rows
    .filter((row) => row.total > 0)
    .toSorted((a, b) => b.total - a.total)
    .map((row, index) => ({
      key: row.key,
      label: row.label,
      color: index === 0 ? 'var(--color-danger)' : (SERIES[index] ?? OTHER),
      values: { total: row.total },
    }))

  return (
    <div className="space-y-2 px-3 py-2" data-testid="lost-reasons">
      <RankedRingBoard
        rows={ranked}
        metrics={[{ key: 'total', label: t('boards.volume'), format: (v) => formatNumber(v, i18n.language) }]}
        testId="lost-reasons-board"
      />
      <Link to="/leads?status[]=lost" className="pressable t-caption inline-flex" data-testid="lost-reasons-open">
        {t('boards.open')}
      </Link>
    </div>
  )
}
