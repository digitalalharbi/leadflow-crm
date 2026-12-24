import { useQuery } from '@tanstack/react-query'
import { BadgeCheck, CircleHelp, CircleSlash, Hourglass, PhoneOff, UserRound, Workflow } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchQualificationBoard, type QualificationBoardData } from '@/features/qualification'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import type { LeadFilters } from '@/features/leads'

type Key = 'qualified' | 'needs_review' | 'unreachable' | 'not_qualified' | 'unassessed'

const TILES: Array<{ key: Key; Icon: LucideIcon; tone: string }> = [
  { key: 'qualified', Icon: BadgeCheck, tone: 'var(--color-status-won)' },
  { key: 'needs_review', Icon: CircleHelp, tone: 'var(--color-status-contacted)' },
  { key: 'unreachable', Icon: PhoneOff, tone: 'var(--color-status-contacted)' },
  { key: 'not_qualified', Icon: CircleSlash, tone: 'var(--color-status-lost)' },
  { key: 'unassessed', Icon: Hourglass, tone: 'var(--color-ink-muted)' },
]

/**
 * Who is qualified, who is not, who still needs a look — as one strip of chips over the leads list.
 *
 * The numbers come from the same LeadCounters rules the list filter uses, so pressing a chip opens
 * exactly that many rows. The bar underneath is the split between what a rule decided and what a person
 * did; the small chips are the reasons given for "not qualified".
 */
export function QualificationBoard({ filters, onChange }: { filters: LeadFilters; onChange: (next: Partial<LeadFilters>) => void }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['qualification-board'], queryFn: fetchQualificationBoard, refetchInterval: 60_000 })

  if (!data) return null

  const total = Math.max(1, data.counts.open)
  const split = splitOf(data)

  return (
    <div className="space-y-2 border-b border-[var(--color-line)] px-3 py-2.5" data-testid="qualification-board">
      <div className="grid grid-cols-2 gap-1.5 sm:grid-cols-5" role="group" aria-label={t('qualify.board')}>
        {TILES.map(({ key, Icon, tone }) => {
          const on = filters.view === key
          const count = data.counts[key]

          return (
            <button
              key={key}
              type="button"
              aria-pressed={on}
              title={t(`qualify.status.${key}`)}
              data-testid={`qboard-${key}`}
              onClick={() => onChange({ view: on ? undefined : key, page: 1 })}
              className={cn(
                'pressable flex min-w-0 items-center gap-2 rounded-xl px-3 py-2 text-start transition-colors',
                on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] hover:bg-[var(--color-surface-sunken)]',
              )}
            >
              <span className="grid size-7 shrink-0 place-items-center rounded-full" style={on ? undefined : { background: `color-mix(in srgb, ${tone} 16%, transparent)`, color: tone }}>
                <Icon className="size-4" aria-hidden />
              </span>
              <span className="min-w-0">
                <span className="block truncate text-[0.8125rem] opacity-80">{t(`qualify.status.${key}`)}</span>
                <span className="block text-[1.125rem] font-extrabold leading-tight tabular-nums" data-testid={`qboard-${key}-count`}>{formatNumber(count, i18n.language)}</span>
              </span>
            </button>
          )
        })}
      </div>

      <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
        <div className="flex h-2 min-w-24 flex-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" role="img" aria-label={t('qualify.split')} data-testid="qboard-split">
          {split.map((s) => (
            <span key={s.key} title={`${t(`qualify.source.${s.key}`)}: ${s.value}`} style={{ width: `${(s.value / total) * 100}%`, background: s.color }} />
          ))}
        </div>
        <span className="inline-flex items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]" title={t('qualify.source.rule')}><Workflow className="size-3.5" aria-hidden />{formatNumber(data.by_source.rule, i18n.language)}</span>
        <span className="inline-flex items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]" title={t('qualify.source.manual')}><UserRound className="size-3.5" aria-hidden />{formatNumber(data.by_source.manual, i18n.language)}</span>
        {data.reasons.map((r) => (
          <span key={r.reason} className="max-w-36 truncate rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-medium text-[var(--color-ink-muted)]" title={`${t(`qualify.reason.${r.reason}`, { defaultValue: r.reason })}: ${r.count}`} data-testid={`qboard-reason-${r.reason}`}>
            {t(`qualify.reason.${r.reason}`, { defaultValue: r.reason })} · {formatNumber(r.count, i18n.language)}
          </span>
        ))}
      </div>
    </div>
  )
}

function splitOf(data: QualificationBoardData) {
  return [
    { key: 'rule', value: data.by_source.rule, color: 'var(--brand)' },
    { key: 'manual', value: data.by_source.manual, color: 'var(--color-status-qualified)' },
  ]
}
