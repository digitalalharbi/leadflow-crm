import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Flag, MessageCircle, Phone, ShieldAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card } from '@/components/ui'
import { telLink, whatsappLink } from '@/lib/format'
import { fetchRisk, type RiskItem } from '@/features/myDay'

/**
 * The few customers that cost the most if they wait one more day, with the action under the thumb.
 *
 * The server ranks them over every lead this person may see (a rep's own, a manager's whole workspace) and returns the
 * true total, so what is shown never depends on how many cards a screen loaded. The number on the title is the one
 * the late list opens.
 */
export function DayRisk({ now, onCall }: { now: number; onCall: (item: { id: string }, channel: 'call' | 'whatsapp') => void }) {
  const { t } = useTranslation()
  const { data } = useQuery({ queryKey: ['my-day-risk'], queryFn: () => fetchRisk(3), refetchInterval: 60_000 })
  if (!data || data.items.length === 0) return null

  const why = (item: RiskItem): string => {
    const hours = item.due_at ? Math.max(Math.round((now - new Date(item.due_at).getTime()) / 3_600_000), 0) : null
    const span = hours === null ? null : hours < 24 ? t('myDay.hour', { count: Math.max(hours, 1) }) : t('myDay.dayCount', { count: Math.round(hours / 24) })

    return [item.breached ? t('myDay.risk.breached') : span ? t('myDay.risk.late', { span }) : null, item.temperature === 'hot' ? t('myDay.risk.hot') : null].filter(Boolean).join(' · ')
  }

  return (
    <Card className="p-3" data-testid="day-risk">
      <div className="mb-2 flex items-center justify-between gap-2">
        <p className="flex items-center gap-1.5 font-semibold text-[var(--color-danger)]"><ShieldAlert className="size-4" aria-hidden />{t('myDay.risk.title')}</p>
        <Link to="/leads?late=1" data-testid="day-risk-all" className="pressable inline-flex min-h-7 items-center rounded-full bg-[var(--color-chrome-fill)] px-3 text-[0.8125rem] font-medium">
          {t('myDay.risk.all')} {data.total}
        </Link>
      </div>
      <ul className="space-y-1.5">
        {data.items.map((item) => (
          <li key={item.id} className="flex items-center gap-2" data-testid={`risk-${item.id}`}>
            <div className="min-w-0 flex-1">
              <Link to={`/leads/${item.id}`} title={item.name || undefined} className="flex min-h-7 items-center gap-1 font-semibold hover:underline">
                <span className="truncate">{item.name || '—'}</span>{item.priority && <Flag className="size-3.5 shrink-0 text-[var(--color-danger)]" aria-label={t('myDay.risk.priority')} />}
              </Link>
              <p className="t-caption truncate" title={why(item)}>{why(item) || '—'}</p>
            </div>
            <a href={telLink(item.phone) ?? undefined} onClick={() => onCall(item, 'call')} aria-label={t('myDay.call')} data-testid={`risk-call-${item.id}`}
              className="pressable grid size-10 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-[var(--brand-ink)]"><Phone className="size-4" aria-hidden /></a>
            <a href={whatsappLink(item.whatsapp) ?? undefined} target="_blank" rel="noreferrer" onClick={() => onCall(item, 'whatsapp')} aria-label={t('myDay.whatsapp')} data-testid={`risk-wa-${item.id}`}
              className="pressable grid size-10 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><MessageCircle className="size-4" aria-hidden /></a>
          </li>
        ))}
      </ul>
    </Card>
  )
}
