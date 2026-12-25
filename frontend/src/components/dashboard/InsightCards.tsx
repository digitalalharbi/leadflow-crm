import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, ArrowLeft, ArrowRight, CalendarX2, Clock3, Filter, Handshake, KeyRound, Megaphone, Siren, Trophy, X } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { dismissAnomaly, fetchInsights, type InsightCard } from '@/features/insights'
import { BoardCard, BoardGrid } from '@/components/ui'
import { useAuth } from '@/stores/auth'

const ICON: Record<InsightCard['key'], LucideIcon> = {
  holds_expiring: KeyRound, interested_waiting: Clock3, visit_gap: CalendarX2, no_shows: CalendarX2,
  funnel_leak: Filter, best_campaign: Trophy, wasted_spend: Megaphone, top_partner: Handshake,
}

/**
 * What to look at first: anything that moved outside its normal range, then a few short facts —
 * each one a number, a few words and a place to go. Silent when there is nothing to say; no strip
 * at all is better than a confident sentence built on five leads.
 */
export function InsightCards() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const Arrow = i18n.dir() === 'rtl' ? ArrowLeft : ArrowRight

  const { data } = useQuery({ queryKey: ['insights'], queryFn: fetchInsights, staleTime: 2 * 60_000, refetchInterval: 5 * 60_000 })

  const dismiss = useMutation({
    mutationFn: dismissAnomaly,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['insights'] }),
  })

  if (!data || (data.cards.length === 0 && data.anomalies.length === 0)) return null

  const canDismiss = user?.role === 'admin' || user?.role === 'manager'
  const num = (v: number) => new Intl.NumberFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US').format(v)

  return (
    <section className="space-y-2" data-testid="insights" aria-label={t('insights.title')}>
      {data.anomalies.length > 0 && (
        <BoardGrid as="ul" min="20rem" testId="anomalies" className="list-none p-0">
          {data.anomalies.map((a) => (
            <BoardCard
              key={a.id}
              as="li"
              testId={`anomaly-${a.kind}`}
              attrs={{ 'data-severity': a.severity }}
              tone={a.severity === 'critical' ? 'bad' : 'warn'}
              icon={a.severity === 'critical' ? Siren : AlertTriangle}
              title={`${t(`insights.anomaly.${a.kind}`)}${a.subject ? ` — ${a.subject}` : ''}`}
              what={t('insights.observed')}
              whatValue={`${num(a.observed)} / ${num(a.expected)}`}
              decision={t(a.severity === 'critical' ? 'insights.decide.critical' : 'insights.decide.warn')}
              foot={canDismiss ? (
                <button type="button" title={t('insights.dismiss')} data-testid={`dismiss-${a.kind}`} onClick={() => dismiss.mutate(a.id)} className="pressable inline-flex items-center gap-1 text-[var(--brand)]">
                  <X className="size-4" aria-hidden />{t('insights.dismiss')}
                </button>
              ) : undefined}
            />
          ))}
        </BoardGrid>
      )}

      {data.cards.length > 0 && (
        <BoardGrid as="ul" min="15rem" testId="insight-cards" className="list-none p-0">
          {data.cards.map((card) => {
            const sentence = t(`insights.card.${card.key}`, { ...Object.fromEntries(Object.entries(card.values).map(([k, v]) => [k, typeof v === 'number' ? num(v) : v])), count: typeof card.values.count === 'number' ? card.values.count : undefined, from: card.values.from ? t(`revenue.step.${card.values.from === 'visit' ? 'visits' : card.values.from === 'reservation' ? 'reservations' : card.values.from}`) : '', to: card.values.to ? t(`revenue.step.${card.values.to === 'visit' ? 'visits' : card.values.to === 'reservation' ? 'reservations' : card.values.to}`) : '' })

            return (
              <BoardCard
                key={card.key}
                as="li"
                testId={`insight-${card.key}`}
                tone={card.tone === 'good' ? 'good' : card.tone === 'warn' ? 'warn' : card.tone === 'bad' ? 'bad' : 'neutral'}
                icon={ICON[card.key]}
                title={t(`insights.cardTitle.${card.key}`)}
                what={sentence}
                decision={card.href ? t('insights.decide.open') : '—'}
                foot={card.href ? <Link to={card.href} className="inline-flex items-center gap-1 text-[var(--brand)] hover:underline" data-testid={`insight-${card.key}-go`}>{t('insights.decide.open')}<Arrow className="size-4" aria-hidden /></Link> : undefined}
              />
            )
          })}
        </BoardGrid>
      )}
    </section>
  )
}
