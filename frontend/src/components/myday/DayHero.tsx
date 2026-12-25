import { Link } from 'react-router-dom'
import { CalendarCheck, Phone, Zap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Donut, type DonutSegment } from '@/components/visual'
import { TONE_COLOR } from '@/components/visual/tones'
import { FilterChips } from '@/components/boards/FilterChips'
import { Card } from '@/components/ui'
import { formatNumber, telLink } from '@/lib/format'
import { DAY_KINDS, type DayItem, type DayKind, type MyDayBoard } from '@/features/myDay'
import { KIND_STYLE, KIND_TONE } from '@/components/myday/DayCard'

/**
 * The top of «يومي» as ONE board: the ring of what is owed (each part is a list, pressing it filters the cards
 * below), the one to start with, and the next visit. The numbers are the board's own counts, so a part of the ring is
 * exactly as long as the list it opens.
 */
export function DayHero({ board, items, kind, onKind, now, onCall }: {
  board: MyDayBoard
  items: DayItem[]
  kind: '' | DayKind
  onKind: (kind: '' | DayKind) => void
  now: number
  onCall: (item: DayItem, channel: 'call' | 'whatsapp') => void
}) {
  const { t, i18n } = useTranslation()
  const counts = board.counts
  // A breached first contact is a tag on a first contact, not a place a lead lives: it is in the chips, not in the ring.
  const segments: DonutSegment[] = DAY_KINDS.filter((k) => k !== 'sla_breached').map((k) => ({ key: k, label: t(`myDay.kind.${k}`), value: counts[k], color: KIND_STYLE[k].color }))

  const first = items.find((i) => i.kind !== 'unassigned') ?? items[0]
  const upcoming = board.items
    .filter((i) => i.appointment_at && new Date(i.appointment_at).getTime() >= now - 30 * 60_000)
    .toSorted((a, b) => new Date(a.appointment_at as string).getTime() - new Date(b.appointment_at as string).getTime())[0]
  const time = (iso: string) => new Date(iso).toLocaleString(i18n.language, { weekday: 'short', hour: '2-digit', minute: '2-digit' })

  return (
    <Card className="grid gap-0 overflow-hidden lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)]" data-testid="day-hero">
      <div className="min-w-0 space-y-2 p-3">
        <div className="flex items-center gap-3">
          <Donut size={96} thickness={13} legend="none" centerValue={formatNumber(counts.total, i18n.language)} segments={segments} testId="day-ring" />
          <FilterChips
            label={t('myDay.kinds')}
            testId="day-kind"
            value={kind}
            onChange={(k) => onKind(k as '' | DayKind)}
            allLabel={`${t('myDay.all')} ${counts.total}`}
            options={DAY_KINDS.map((k) => ({ key: k, label: `${t(`myDay.kind.${k}`)} ${counts[k]}`, color: KIND_STYLE[k].color }))}
            className="min-w-0 flex-1"
          />
        </div>
      </div>

      <div className="min-w-0 border-t border-[var(--color-line)] bg-[var(--color-surface-muted)] p-3 lg:border-s lg:border-t-0" data-testid="day-first">
        <p className="t-caption mb-1.5 flex items-center gap-1"><Zap className="size-3.5" aria-hidden />{t('myDay.hero.first')}</p>
        {first ? (
          <div className="flex items-center gap-2.5">
            <span className="grid size-9 shrink-0 place-items-center rounded-full" style={{ background: `color-mix(in srgb, ${TONE_COLOR[KIND_TONE[first.kind]]} 16%, transparent)`, color: TONE_COLOR[KIND_TONE[first.kind]] }}>
              {(() => { const I = KIND_STYLE[first.kind].Icon; return <I className="size-4" aria-hidden /> })()}
            </span>
            <div className="min-w-0 flex-1">
              <Link to={`/leads/${first.id}`} title={first.name} className="block truncate font-semibold hover:underline">{first.name}</Link>
              <p className="t-caption truncate">{t(`myDay.decision.${first.kind}`)}</p>
            </div>
            {first.kind !== 'unassigned' && first.phone && (
              <a href={telLink(first.phone) ?? undefined} onClick={() => onCall(first, 'call')} aria-label={t('myDay.call')} className="pressable grid size-10 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-[var(--brand-ink)]" data-testid="day-first-call">
                <Phone className="size-4" aria-hidden />
              </a>
            )}
          </div>
        ) : <p className="text-[var(--color-ink-subtle)]">—</p>}
      </div>

      <div className="min-w-0 border-t border-[var(--color-line)] p-3 lg:border-s lg:border-t-0" data-testid="day-next-visit">
        <p className="t-caption mb-1.5 flex items-center gap-1"><CalendarCheck className="size-3.5" aria-hidden />{t('myDay.hero.appointment')}</p>
        {upcoming ? (
          <Link to={`/leads/${upcoming.id}`} className="flex items-center gap-2.5 hover:underline" title={upcoming.name}>
            <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[var(--brand)]"><CalendarCheck className="size-4" aria-hidden /></span>
            <span className="min-w-0">
              <span className="block truncate font-semibold">{upcoming.name}</span>
              <span className="t-caption block truncate tabular-nums">{time(upcoming.appointment_at as string)}{upcoming.project?.name ? ` · ${upcoming.project.name}` : ''}</span>
            </span>
          </Link>
        ) : <p className="text-[var(--color-ink-subtle)]">{t('myDay.hero.none')}</p>}
      </div>
    </Card>
  )
}
