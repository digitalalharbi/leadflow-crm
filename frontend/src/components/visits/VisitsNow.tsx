import { useState } from 'react'
import { ArrowUpRight, CalendarX, ChevronLeft, ChevronRight, ClipboardCheck, Clock, KeyRound, UserX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Card } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { VISIT_BUCKETS, type VisitAttentionKind, type VisitBucket, type VisitsSummary } from '@/features/visits'
import { formatNumber } from '@/lib/format'
import { barWidth } from '@/components/boards/boardMath'

const KIND: Record<VisitAttentionKind, { Icon: LucideIcon; tone: Tone; doKey: string; bucket: VisitBucket | null }> = {
  unanswered: { Icon: Clock, tone: 'warn', doKey: 'doUnanswered', bucket: 'requested' },
  past_unclosed: { Icon: CalendarX, tone: 'bad', doKey: 'doPast', bucket: null },
  no_result: { Icon: ClipboardCheck, tone: 'warn', doKey: 'doNoResult', bucket: 'needs_result' },
  missed: { Icon: UserX, tone: 'bad', doKey: 'doMissed', bucket: 'no_show' },
}

/**
 * What to do first about visits, ranked by the server over every visit this person may see: the five that wait on
 * someone longest, the funnel of the last 90 days and the no-show rate. Each card is one press from the move.
 * An unmeasured figure is a dash, never a zero.
 */
export function VisitsNow({ summary, onPick, onHolds }: { summary: VisitsSummary | undefined; onPick: (bucket: VisitBucket) => void; onHolds?: () => void }) {
  const { t, i18n } = useTranslation()
  // On a phone one attention card is shown at a time, so four cards are not four screens.
  const [at, setAt] = useState(0)
  if (!summary) return null
  const expiring = summary.holds?.expiring ?? 0
  const off = expiring > 0 ? 1 : 0
  const pages = off + summary.attention.length
  const here = Math.min(at, Math.max(0, pages - 1))
  const f = summary.funnel
  const steps = (['asked', 'booked', 'held', 'reservation'] as const).map((k) => ({ k, n: f[k] }))
  const top = Math.max(1, ...steps.map((s) => s.n))
  const open = VISIT_BUCKETS.reduce((sum, b) => sum + summary.buckets[b], 0)
  const ago = (h: number) => (h >= 48 ? t('visits.now.days', { count: Math.floor(h / 24) }) : t('visits.now.hours', { count: h }))

  if (summary.attention_total === 0 && f.asked === 0 && open === 0 && expiring === 0) return null

  return (
    <div className="mt-3 space-y-3" data-testid="visits-now">
      <Card className="p-3" data-testid="visits-funnel">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <p className="t-section-title">{t('visits.now.title')} · <span data-testid="visits-attention-total" className="tabular-nums">{formatNumber(summary.attention_total, i18n.language)}</span></p>
          <span className="t-caption" data-testid="visits-no-show-rate">{t('visits.now.noShowRate')} {summary.no_show_rate === null ? '—' : `${formatNumber(summary.no_show_rate, i18n.language)}%`}</span>
        </div>
        <div className="mt-2 grid grid-cols-4 gap-2">
          {steps.map(({ k, n }) => (
            <div key={k} className="min-w-0" data-testid={`visits-funnel-${k}`}>
              <div className="h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]"><div className="h-full rounded-full bg-[var(--brand)]" style={{ width: `${barWidth(n, top, 6)}%` }} /></div>
              <p className="mt-1 truncate text-[0.75rem] text-[var(--color-ink-muted)]" title={t(`visits.now.funnel.${k}`)}>{t(`visits.now.funnel.${k}`)}</p>
              <p className="text-[1.125rem] font-bold leading-none tabular-nums">{formatNumber(n, i18n.language)}</p>
            </div>
          ))}
        </div>
      </Card>

      {pages > 1 && (
        <div className="flex items-center justify-between gap-2 sm:hidden" data-testid="visits-attention-pager">
          <button type="button" className="chrome-circle !size-9" aria-label={t('common.previous')} disabled={here === 0} onClick={() => setAt(here - 1)}><ChevronRight className="size-4 ltr:rotate-180" aria-hidden /></button>
          <span className="text-[0.875rem] font-semibold tabular-nums" dir="ltr">{here + 1} / {pages}</span>
          <button type="button" className="chrome-circle !size-9" aria-label={t('common.next')} disabled={here >= pages - 1} onClick={() => setAt(here + 1)}><ChevronLeft className="size-4 ltr:rotate-180" aria-hidden /></button>
        </div>
      )}

      {expiring > 0 && (
        <BoardCard
          className={here !== 0 ? 'max-sm:!hidden' : undefined}
          testId="visits-holds-expiring"
          tone="bad"
          icon={KeyRound}
          title={t('visits.now.holdsTitle')}
          figure={formatNumber(expiring, i18n.language)}
          what={t('visits.now.holdsWhat')}
          decision={t('visits.now.holdsDo')}
          foot={onHolds ? <button type="button" className="pressable t-small inline-flex items-center gap-1 rounded-full px-2.5 py-1 font-medium hover:underline" onClick={onHolds} data-testid="visits-holds-open">{t('visits.now.all')}</button> : undefined}
        />
      )}

      {summary.attention.length > 0 && (
        <>
        <BoardGrid min="16rem" fill testId="visits-attention">
          {summary.attention.map((a, index) => {
            const { Icon, tone, doKey, bucket } = KIND[a.kind]

            return (
              <BoardCard
                key={a.id}
                className={index + off !== here ? 'max-sm:!hidden' : undefined}
                testId={`visits-attention-${a.id}`}
                attrs={{ 'data-kind': a.kind }}
                tone={tone}
                icon={Icon}
                title={a.lead?.name ?? '—'}
                what={t(`visits.now.${a.kind}`)}
                whatValue={ago(a.hours)}
                decision={t(`visits.now.${doKey}`)}
                foot={(
                  <>
                    {bucket && <button type="button" className="pressable t-small inline-flex items-center gap-1 rounded-full px-2.5 py-1 font-medium hover:underline" onClick={() => onPick(bucket)} data-testid={`visits-attention-pick-${a.kind}`}>{t('visits.now.all')}</button>}
                    {a.lead && <Link to={`/leads/${a.lead.id}`} className="t-small inline-flex items-center gap-1 px-2 py-1 hover:underline" data-testid={`visits-attention-lead-${a.id}`}><ArrowUpRight className="size-3.5" aria-hidden />{a.lead.name}</Link>}
                  </>
                )}
              />
            )
          })}
        </BoardGrid>
        </>
      )}
    </div>
  )
}
