import { CalendarCheck, CalendarClock, CalendarDays, ClipboardCheck, KeyRound, UserX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card } from '@/components/ui'
import { TONE_COLOR, TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'
import { VISIT_BUCKETS, type VisitBucket } from '@/features/visits'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { barWidth } from '@/components/boards/boardMath'

export type VisitsArea = 'visits' | 'calendar' | 'reservations'

const TILES: Array<{ key: string; area: VisitsArea; bucket?: VisitBucket; Icon: LucideIcon; tone: Tone }> = [
  { key: 'requested', area: 'visits', bucket: 'requested', Icon: CalendarClock, tone: 'warn' },
  { key: 'upcoming', area: 'visits', bucket: 'upcoming', Icon: CalendarCheck, tone: 'good' },
  { key: 'needs_result', area: 'visits', bucket: 'needs_result', Icon: ClipboardCheck, tone: 'warn' },
  { key: 'no_show', area: 'visits', bucket: 'no_show', Icon: UserX, tone: 'bad' },
  { key: 'holds', area: 'reservations', Icon: KeyRound, tone: 'brand' },
  { key: 'calendar', area: 'calendar', Icon: CalendarDays, tone: 'neutral' },
]

/**
 * The step between "interested" and "sold" as ONE board: asked for, coming up, waiting for a result, missed, units on
 * hold, and the calendar. Each tile is the list it names and its number is that list's length; a tile that needs an
 * action is coloured, never hidden when empty. It replaces the tab strip and the bucket buttons that sat one above the other.
 */
export function VisitsBoard({ area, bucket, counts, holds, onPick, canVisits = true, canHolds = true }: {
  area: VisitsArea
  bucket: VisitBucket
  counts: Record<VisitBucket, number> | undefined
  holds: number | undefined
  onPick: (area: VisitsArea, bucket?: VisitBucket) => void
  /** A role that may read reservations but not visits (finance) is not offered the visit lists or the calendar, and the other way round. */
  canVisits?: boolean
  canHolds?: boolean
}) {
  const { t, i18n } = useTranslation()
  const total = Math.max(1, VISIT_BUCKETS.reduce((sum, b) => sum + (counts?.[b] ?? 0), 0) + (holds ?? 0))

  return (
    <Card className="flex flex-wrap gap-2 p-2.5" data-testid="visits-board">
      {TILES.filter((tile) => (tile.area === 'reservations' ? canHolds : canVisits)).map(({ key, area: tileArea, bucket: tileBucket, Icon, tone }) => {
        const on = area === tileArea && (tileBucket === undefined || tileBucket === bucket)
        const count = tileBucket ? counts?.[tileBucket] : key === 'holds' ? holds : undefined
        const calls = tone !== 'brand' && tone !== 'good' && tone !== 'neutral' && (count ?? 0) > 0
        const share = count === undefined ? null : barWidth(count, total, 6)

        return (
          <button
            key={key}
            type="button"
            aria-pressed={on}
            data-testid={tileBucket ? `visit-bucket-${tileBucket}` : `tab-${tileArea}`}
            onClick={() => onPick(tileArea, tileBucket)}
            className={cn(
              'pressable flex min-w-0 flex-[1_1_7rem] sm:flex-[1_1_9rem] flex-col gap-1.5 rounded-[var(--radius-card)] border p-2.5 text-start transition-colors',
              on ? 'border-transparent bg-[var(--brand)] text-[var(--brand-ink)] shadow-[var(--shadow-card)]' : 'border-[var(--color-line)] bg-[var(--color-surface)] hover:bg-[var(--color-surface-muted)]',
            )}
          >
            <span className="flex items-center gap-2">
              <span className="grid size-7 shrink-0 place-items-center rounded-full" style={on ? { background: 'rgb(255 255 255 / 0.2)' } : { background: TONE_TINT[tone], color: TONE_INK[tone] }}>
                <Icon className="size-4" aria-hidden />
              </span>
              <span className="min-w-0 flex-1 truncate text-[0.875rem] font-medium" title={t(`visits.board.${key}`)}>{t(`visits.board.${key}`)}</span>
            </span>
            {count !== undefined || key === 'calendar' ? (
              <span className="text-[1.5rem] font-extrabold leading-none tabular-nums" style={on || !calls ? undefined : { color: TONE_COLOR.bad }} data-testid={tileBucket ? `visit-bucket-count-${tileBucket}` : undefined}>
                {key === 'calendar' ? '' : formatNumber(count ?? 0, i18n.language)}
              </span>
            ) : <span className="text-[1.5rem] font-extrabold leading-none">·</span>}
            <span className="h-1 overflow-hidden rounded-full" style={{ background: on ? 'rgb(255 255 255 / 0.25)' : 'var(--color-chrome-fill)' }} aria-hidden>
              {share !== null && key !== 'calendar' && <span className="block h-full rounded-full" style={{ width: `${share}%`, background: on ? 'currentColor' : TONE_COLOR[tone] }} />}
            </span>
          </button>
        )
      })}
    </Card>
  )
}
