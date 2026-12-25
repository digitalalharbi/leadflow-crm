import { Link } from 'react-router-dom'
import { Flag, MessageCircle, Phone, ShieldAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card } from '@/components/ui'
import { telLink, whatsappLink } from '@/lib/format'
import { rankRisk, type DayItem, type MyDayBoard } from '@/features/myDay'

/**
 * The few customers that cost the most if they wait one more day, each with the action under the thumb. The number on
 * the title is the board's own «متأخر» count, and pressing it opens exactly that list below.
 */
export function DayRisk({ board, now, onKind, onCall }: {
  board: MyDayBoard
  now: number
  onKind: (kind: 'overdue' | 'sla_breached') => void
  onCall: (item: DayItem, channel: 'call' | 'whatsapp') => void
}) {
  const { t } = useTranslation()
  const ranked = rankRisk(board.items, now)
  if (ranked.length === 0) return null


  return (
    <Card className="p-3" data-testid="day-risk">
      <div className="mb-2 flex items-center justify-between gap-2">
        <p className="flex items-center gap-1.5 font-semibold text-[var(--color-danger)]"><ShieldAlert className="size-4" aria-hidden />{t('myDay.risk.title')}</p>
        <span className="flex items-center gap-1.5">
          {board.counts.sla_breached > 0 && (
            <button type="button" onClick={() => onKind('sla_breached')} data-testid="day-risk-breached" className="pressable min-h-7 rounded-full bg-[var(--color-danger)]/12 px-3 text-[0.8125rem] font-medium text-[var(--color-danger)]">
              {t('myDay.kind.sla_breached')} {board.counts.sla_breached}
            </button>
          )}
          <button type="button" onClick={() => onKind('overdue')} data-testid="day-risk-all" className="pressable min-h-7 rounded-full bg-[var(--color-chrome-fill)] px-3 text-[0.8125rem] font-medium">
            {t('myDay.risk.all')} {board.counts.overdue}
          </button>
        </span>
      </div>
      <ul className="space-y-1.5">
        {ranked.map(({ item, breached, hot }) => {
          const days = item.due_at ? Math.max(Math.round((now - new Date(item.due_at).getTime()) / 3_600_000), 0) : null
          const span = days === null ? null : days < 24 ? t('myDay.hour', { count: Math.max(days, 1) }) : t('myDay.dayCount', { count: Math.round(days / 24) })
          const why = [breached ? t('myDay.risk.breached') : span ? t('myDay.risk.late', { span }) : null, hot ? t('myDay.risk.hot') : null].filter(Boolean).join(' · ')

          return (
            <li key={item.id} className="flex items-center gap-2" data-testid={`risk-${item.id}`}>
              <div className="min-w-0 flex-1">
                <Link to={`/leads/${item.id}`} title={item.name || undefined} className="flex min-h-7 items-center gap-1 font-semibold hover:underline">
                  <span className="truncate">{item.name || '—'}</span>{item.priority && <Flag className="size-3.5 shrink-0 text-[var(--color-danger)]" aria-label={t('myDay.risk.priority')} />}
                </Link>
                <p className="t-caption truncate" title={why}>{why || '—'}</p>
              </div>
              <a href={telLink(item.phone) ?? undefined} onClick={() => onCall(item, 'call')} aria-label={t('myDay.call')} data-testid={`risk-call-${item.id}`}
                className="pressable grid size-10 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-[var(--brand-ink)]"><Phone className="size-4" aria-hidden /></a>
              <a href={whatsappLink(item.whatsapp, item.message?.full) ?? undefined} target="_blank" rel="noreferrer" onClick={() => onCall(item, 'whatsapp')} aria-label={t('myDay.whatsapp')} data-testid={`risk-wa-${item.id}`}
                className="pressable grid size-10 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><MessageCircle className="size-4" aria-hidden /></a>
            </li>
          )
        })}
      </ul>
    </Card>
  )
}
