import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { fetchPersonSales } from '@/features/leads'
import { formatCurrency, formatDate } from '@/lib/format'

/**
 * What this person bought: one row per won opportunity with its amount, date and who closed it. The header number is the
 * length of the list. The server returns only the sales the viewer may open, so a rep sees their own customers' only.
 */
export function PersonSales({ leadId }: { leadId: string }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['lead-person-sales', leadId], queryFn: () => fetchPersonSales(leadId), staleTime: 60_000 })

  if (!data || data.length === 0) return null

  return (
    <Card data-testid="person-sales">
      <CardBody className="space-y-2">
        <h3 className="text-[1rem] font-bold">{t('personSales.title', { count: data.length })}</h3>
        <ul className="space-y-1.5">
          {data.map((s) => (
            <li key={s.id}>
              <Link to={`/leads/${s.id}`} className="flex min-w-0 items-center gap-2 rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2" data-testid="person-sale">
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-[0.9375rem] font-semibold" title={s.project ?? ''}>{s.project ?? t('personSales.noProject')}</span>
                  <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]">{[s.won_at ? formatDate(s.won_at, i18n.language) : null, s.owner].filter(Boolean).join(' · ') || '—'}</span>
                </span>
                <span className="shrink-0 text-[0.9375rem] font-bold tabular-nums">{formatCurrency(s.amount, 'SAR', i18n.language)}</span>
              </Link>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}
