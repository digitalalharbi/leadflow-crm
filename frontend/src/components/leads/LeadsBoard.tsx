import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { BadgeCheck, BellRing, Clock3, Flame, MessageCircleReply, Sparkles, Target, TrendingUp, UserX, Users2 } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { fetchQualificationBoard } from '@/features/qualification'
import type { LeadFilters } from '@/features/leads'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { humaniseDuration } from '@/components/charts/duration'
import { platformColor } from '@/components/charts'
import { AreaTrend } from '@/components/visual'
import { TONE_COLOR, type Tone } from '@/components/visual/tones'
import { CLASSIFICATION_COLOR, CLASSIFICATION_ORDER } from '@/components/visual/classification'
import { BoardCard, BoardGrid, Card, MetricPill, Skeleton } from '@/components/ui'
import { PlatformChips } from '@/components/ui/PlatformChips'
import { CLEARED, isActive, NEW_KEYS, SavedViews, SEGMENTS, type SegmentCounts, type SegmentKey } from '@/components/leads/LeadSegments'
import type { ClassificationKey } from '@/types/api'
import { barWidth } from '@/components/boards/boardMath'

interface OverviewData {
  health: {
    total: number
    today?: number
    awaiting_follow_up?: number
    hot: number
    qualified: number
    qualified_rate: number | null
    win_rate: number | null
    avg_response_seconds: number | null
    /** Median of first contact minus arrival: the dashboard's own figure. The average (kept) is dragged up by a few slow leads. */
    median_response_seconds?: number | null
  }
  classification: { key: ClassificationKey; count: number }[]
  sources: { key: string; count: number }[]
  trend: { date: string; count: number }[]
}

const percent = (v: number | null) => (v === null ? '—' : <span dir="ltr">{v}%</span>)

/** The six lists a person works from first: each is a tile that is also the filter, and its number is the length of the list it opens. */
const LANES: Array<{ key: SegmentKey; Icon: LucideIcon; tone: Tone; managerOnly?: boolean }> = [
  { key: 'awaiting_contact', Icon: BellRing, tone: 'bad' },
  { key: 'overdue', Icon: Clock3, tone: 'bad' },
  { key: 'replied', Icon: MessageCircleReply, tone: 'warn' },
  { key: 'hot', Icon: Flame, tone: 'warn' },
  { key: 'new_today', Icon: Sparkles, tone: 'good' },
  { key: 'unassigned', Icon: UserX, tone: 'warn', managerOnly: true },
]

const QUALIFY: Array<{ key: 'qualified' | 'needs_review' | 'unreachable' | 'not_qualified' | 'unassessed'; tone: Tone }> = [
  { key: 'qualified', tone: 'good' },
  { key: 'needs_review', tone: 'warn' },
  { key: 'unreachable', tone: 'warn' },
  { key: 'not_qualified', tone: 'bad' },
  { key: 'unassessed', tone: 'neutral' },
]

/**
 * The leads list, seen from above, as ONE board instead of four stacked blocks.
 *
 * Left: the lanes (each tile is a filter whose number is the length of the list it opens, with a bar for its share of
 * the open leads), the other lists as chips, the qualification chips and the saved lists. Right: the figures that move
 * (today, hot, qualified, conversion, response), the daily trend, the quality split as a bar you can press, and the
 * sources as platform chips that filter the list. Everything is read from the same endpoints the list is, so the board
 * and the rows beneath it cannot disagree.
 */
export function LeadsBoard({ query, filters, onChange, showUnassigned }: {
  query: Record<string, unknown>
  filters: LeadFilters
  onChange: (next: Partial<LeadFilters>) => void
  showUnassigned: boolean
}) {
  const { t, i18n } = useTranslation()
  const [more, setMore] = useState(false)
  const { page: _page, per_page: _perPage, sort: _sort, direction: _direction, ...scope } = query

  const { data: counts } = useQuery({ queryKey: ['lead-segments'], queryFn: () => apiGet<SegmentCounts>('/leads/segments'), refetchInterval: 60_000 })
  const { data: overview } = useQuery({ queryKey: ['leads', 'overview', scope], queryFn: () => apiGet<OverviewData>('/leads/overview', scope) })
  const { data: qualification } = useQuery({ queryKey: ['qualification-board'], queryFn: fetchQualificationBoard, refetchInterval: 60_000 })

  if (!overview) return <Skeleton className="mb-3 h-56 w-full" />

  const { health } = overview
  const open = Math.max(1, health.total)
  const num = (n: number | undefined) => (n === undefined ? '·' : formatNumber(n, i18n.language))
  const laneKeys = new Set(LANES.map((l) => l.key))
  // "All" has a chip of its own at the start of the row, so it is not one of the others: every list is drawn once.
  const rest = SEGMENTS.filter((s) => s.key !== 'all' && !laneKeys.has(s.key) && (s.key !== 'hot_unassigned' || showUnassigned) && s.key !== 'unassigned')
  const shown = more ? rest : rest.filter((s) => ['mine_today', 'priority', 'due_today', 'qualified'].includes(s.key) || isActive(s.key, filters))
  const sourceNames = Object.fromEntries(overview.sources.map((s) => [s.key, s.key === 'other' ? t('leadsOverview.other') : t(`platforms.${s.key}`, { defaultValue: s.key })]))
  const classTotal = Math.max(1, overview.classification.reduce((sum, c) => sum + c.count, 0))
  const trend = overview.trend.map((p) => ({
    label: new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short' }).format(new Date(p.date)),
    value: p.count,
  }))
  const platform = filters.platform?.[0] ?? ''

  return (
    <Card className="mb-3 overflow-hidden" data-testid="leads-overview">
      <div className="grid gap-0 lg:grid-cols-[minmax(0,1fr)_21rem]">
        <div className="min-w-0 space-y-2.5 p-3">
          <div role="group" aria-label={t('leads.segments.label')} data-testid="lead-segments" className="space-y-2.5">
            {/* The lanes: a tile is a list, its number is the list's length, its bar is its share of what is open. */}
            <BoardGrid min="9rem" fill testId="lead-lanes">
              {LANES.filter((l) => !l.managerOnly || showUnassigned).map(({ key, Icon, tone }) => {
                const on = isActive(key, filters)
                const count = counts?.[key]
                const live = tone === 'bad' && (count ?? 0) > 0
                const share = count === undefined ? null : barWidth(count, open, 6)

                return (
                  <BoardCard
                    key={key}
                    testId={`lane-${key}`}
                    openTestId={`segment-${key}`}
                    wholeCard
                    active={on}
                    onOpen={() => onChange({ ...CLEARED, ...SEGMENTS.find((s) => s.key === key)?.apply })}
                    title={t(`leads.segments.${key}`)}
                    icon={Icon}
                    tone={live ? 'bad' : tone === 'bad' ? 'neutral' : tone}
                    figure={<span data-testid={`segment-${key}-count`}>{num(count)}</span>}
                    share={share}
                  />
                )
              })}
            </BoardGrid>

            {/* Every other list, as chips. The list being read always shows, even one that lives behind "more". */}
            <div className="flex flex-wrap items-center gap-1.5">
              <Chip testId="segment-all" on={isActive('all', filters)} Icon={Users2} label={t('leads.segments.all')} count={counts?.all} lang={i18n.language} onClick={() => onChange({ ...CLEARED })} />
              {shown.map(({ key, Icon, apply }) => (
                <Chip
                  key={key}
                  testId={`segment-${key}`}
                  on={isActive(key, filters)}
                  Icon={Icon}
                  label={NEW_KEYS.includes(key) ? t(`leadsHub.segments.${key}`) : t(`leads.segments.${key}`)}
                  count={counts?.[key]}
                  lang={i18n.language}
                  onClick={() => onChange({ ...CLEARED, ...apply })}
                />
              ))}
              <button
                type="button"
                aria-expanded={more}
                data-testid="segments-more"
                onClick={() => setMore((v) => !v)}
                className="pressable inline-flex items-center rounded-full border border-dashed border-[var(--color-border-strong)] px-2.5 py-1 text-[0.875rem] font-medium text-[var(--color-ink-muted)]"
              >
                {more ? t('leadsBoard.less') : t('leadsBoard.more', { count: rest.length - shown.length })}
              </button>
              <SavedViews filters={filters} onChange={onChange} />
            </div>
          </div>

          {/* Who is qualified: five chips and the split between what a rule decided and what a person did. */}
          {qualification && (
            <div className={cn('flex-wrap items-center gap-1.5 border-t border-[var(--color-line)] pt-2.5', more ? 'flex' : 'hidden md:flex')} data-testid="qualification-board" role="group" aria-label={t('qualify.board')}>
              <Target className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
              {QUALIFY.map(({ key, tone }) => {
                const on = filters.view === key

                return (
                  <button
                    key={key}
                    type="button"
                    aria-pressed={on}
                    title={t(`qualify.status.${key}`)}
                    data-testid={`qboard-${key}`}
                    onClick={() => onChange({ view: on ? undefined : key, page: 1 })}
                    className={cn('pressable inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium', on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
                  >
                    <span aria-hidden className="size-2 rounded-full" style={{ background: on ? 'currentColor' : TONE_COLOR[tone] }} />
                    <span className="truncate">{t(`qualify.status.${key}`)}</span>
                    <b className="tabular-nums" data-testid={`qboard-${key}-count`}>{formatNumber(qualification.counts[key], i18n.language)}</b>
                  </button>
                )
              })}
              {qualification.reasons.slice(0, 3).map((r) => (
                <span key={r.reason} className="max-w-36 truncate rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] text-[var(--color-ink-muted)]" title={`${t(`qualify.reason.${r.reason}`, { defaultValue: r.reason })}: ${r.count}`} data-testid={`qboard-reason-${r.reason}`}>
                  {t(`qualify.reason.${r.reason}`, { defaultValue: r.reason })} · {formatNumber(r.count, i18n.language)}
                </span>
              ))}
            </div>
          )}
        </div>

        {/* The figures that move, the trend, the quality split and the sources: one column, no blank cell. */}
        <aside className={cn('min-w-0 space-y-2.5 border-t border-[var(--color-line)] bg-[var(--color-surface-muted)] p-3 lg:border-s lg:border-t-0', more ? '' : 'max-lg:hidden')} data-testid="leads-side">
          <div className="flex flex-wrap gap-1.5">
            <MetricPill icon={Users2} label={t('leadsOverview.today')} value={formatNumber(health.today ?? 0, i18n.language)} testId="lk-today" tone="brand" />
            <MetricPill icon={Users2} label={t('leadsOverview.ofTotal', { count: health.total }).replace(/[\d٠-٩,٬]+/, '').trim() || t('leadsBoard.total')} value={<span data-testid="lk-total">{formatNumber(health.total, i18n.language)}</span>} />
            <MetricPill icon={Flame} label={t('leadsOverview.hot')} value={<span data-testid="lk-hot">{formatNumber(health.hot, i18n.language)}</span>} tone="bad" />
            <MetricPill icon={BadgeCheck} label={t('leadsOverview.qualified')} value={<span data-testid="lk-qualified">{percent(health.qualified_rate)}</span>} tone="good" />
            <MetricPill icon={TrendingUp} label={t('leadsOverview.conversion')} value={<span data-testid="lk-conversion">{percent(health.win_rate)}</span>} tone="good" />
            <MetricPill icon={Clock3} label={t('leadsOverview.response')} value={<span data-testid="lk-response">{(health.median_response_seconds ?? null) === null ? '—' : humaniseDuration(health.median_response_seconds as number, t)}</span>} />
          </div>

          <AreaTrend testId="lead-trend" height={88} valueLabel={t('leadsOverview.trend')} points={trend} />

          {/* Quality as one bar: each part is a filter and its share of the leads on screen. */}
          <div data-testid="lead-quality-donut" className="space-y-1">
            <div className="flex h-2.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" role="group" aria-label={t('pipelineBoard.quality')}>
              {CLASSIFICATION_ORDER.map((key) => {
                const count = overview.classification.find((c) => c.key === key)?.count ?? 0
                const on = filters.classification?.includes(key)

                return count > 0 ? (
                  <button
                    key={key}
                    type="button"
                    aria-pressed={Boolean(on)}
                    title={`${t(`classification.${key}`)}: ${formatNumber(count, i18n.language)}`}
                    onClick={() => onChange({ classification: on ? undefined : [key], page: 1 })}
                    className={cn('h-full transition-opacity', filters.classification?.length && !on && 'opacity-35')}
                    style={{ width: `${barWidth(count, classTotal)}%`, background: CLASSIFICATION_COLOR[key] }}
                  />
                ) : null
              })}
            </div>
          </div>

          {overview.sources.length > 0 && (
            <div data-testid="source-donut">
              <PlatformChips
                label={t('leadsOverview.sources')}
                allLabel={t('leads.segments.all')}
                platforms={overview.sources.map((s) => s.key).filter((k) => k !== 'other')}
                names={sourceNames}
                value={platform}
                onChange={(p) => onChange({ platform: p ? [p] : undefined, page: 1 })}
                testId="leads-source-chips"
              />
              <div className="mt-1.5 flex h-2 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
                {overview.sources.map((s) => <span key={s.key} title={`${sourceNames[s.key]}: ${s.count}`} style={{ width: `${barWidth(s.count, open)}%`, background: platformColor(s.key) }} />)}
              </div>
            </div>
          )}
        </aside>
      </div>
    </Card>
  )
}

function Chip({ testId, on, Icon, label, count, lang, onClick }: { testId: string; on: boolean; Icon: LucideIcon; label: string; count: number | undefined; lang: string; onClick: () => void }) {
  return (
    <button
      type="button"
      aria-pressed={on}
      data-testid={testId}
      onClick={onClick}
      className={cn(
        'pressable inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium',
        on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
      )}
    >
      <Icon className="size-3.5" aria-hidden />
      {label}
      <b className="tabular-nums" data-testid={`${testId}-count`}>{count === undefined ? '·' : formatNumber(count, lang)}</b>
    </button>
  )
}
